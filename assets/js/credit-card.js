/*****************************************************
 * credit-card.js (Optimized with better error handling)
 *****************************************************/

window.squareCard = null; // We'll store the Square card instance globally
window.cardInitializationInProgress = false; // Prevent concurrent initialization

// Update this mapping if you need specific brand codes.
const cardTypeMapping = {
	visa: 'VISA',
	mastercard: 'MASTERCARD',
	amex: 'AMERICAN_EXPRESS',
	discover: 'DISCOVER',
	jcb: 'JCB',
	diners: 'DINERS_CLUB',
	union: 'UNIONPAY',
};

/**
 * Initialize Credit Card Payment (attach the card fields if not already).
 *
 * Called by square-gateway.js after forcibly removing old .sq-card-wrapper.
 *
 * @param {Object} payments       Instance of Square.payments().
 * @param {Object} paymentRequest Payment request object (unused, kept for compatibility).
 */
async function initCreditCardPayment( payments, paymentRequest ) {
	// eslint-disable-line no-unused-vars
	// Prevent concurrent initialization
	if ( window.cardInitializationInProgress ) {
		// eslint-disable-next-line no-console
		console.log( 'Card initialization already in progress' );
		return;
	}

	const container = document.getElementById( 'card-container' );
	if ( ! container ) {
		console.error( 'No #card-container found on the page.' );
		return;
	}

	// If there's already an iframe in the container with a valid instance, skip
	const existingIframe = container.querySelector(
		'.sq-card-iframe-container iframe'
	);
	if ( existingIframe && window.squareCard ) {
		// Verify the card instance is still valid
		try {
			// If we can access the card instance, it's still valid
			if (
				window.squareCard &&
				typeof window.squareCard.tokenize === 'function'
			) {
				console.log(
					'Card already initialized and valid, skipping reinitialization'
				);
				return;
			}
		} catch ( e ) {
			// Instance is invalid, continue with reinitialization
			console.log( 'Card instance invalid, reinitializing' );
		}
	}

	window.cardInitializationInProgress = true;

	try {
		// Ensure payments object is valid
		if ( ! payments || typeof payments.card !== 'function' ) {
			throw new Error( 'Invalid payments object' );
		}

		const cardInstance = await payments.card();
		window.squareCard = cardInstance;

		// The attach call is async; returns a promise once the field is mounted
		await cardInstance.attach( '#card-container' );
		console.log( 'Credit card form initialized successfully' );
	} catch ( e ) {
		console.error( 'Failed to initialize card:', e );
		window.squareCard = null; // Reset on failure
		logPaymentError(
			'Failed to initialize payment form. Please refresh the page.'
		);
	} finally {
		window.cardInitializationInProgress = false;
	}
}

/**
 * Process Credit Card Payment
 * @param payments
 * @param creditCardPaymentRequest
 */
async function processCreditCardPayment( payments, creditCardPaymentRequest ) {
	const savedPaymentToken = jQuery(
		'input[name="wc-squaresync_credit-payment-token"]:checked'
	).val();
	if ( savedPaymentToken && savedPaymentToken !== 'new' ) {
		// Using a saved payment method, skip card processing
		console.log( 'Using saved payment method:', savedPaymentToken );
		return true;
	}

	if ( ! window.squareCard ) {
		console.error(
			"Card form not initialized (no 'window.squareCard' instance)."
		);
		logPaymentError(
			'Payment form not ready. Please wait a moment and try again.'
		);
		// Try to reinitialize if payments object is available
		if ( payments ) {
			await initCreditCardPayment( payments, creditCardPaymentRequest );
			// Check again after attempted reinitialization
			if ( ! window.squareCard ) {
				return false;
			}
		} else {
			return false;
		}
	}

	if ( ! creditCardPaymentRequest || ! creditCardPaymentRequest.total ) {
		console.error(
			'Payment request object is missing or total is missing.'
		);
		logPaymentError( 'Payment request object is not available.' );
		return false;
	}

	try {
		jQuery( '#payment-loader' ).show();

		// Add a timeout for tokenization to prevent hanging
		const tokenizePromise = window.squareCard.tokenize();
		const timeoutPromise = new Promise( ( _, reject ) =>
			setTimeout(
				() => reject( new Error( 'Tokenization timeout' ) ),
				30000
			)
		);

		// Race between tokenization and timeout
		const tokenResult = await Promise.race( [
			tokenizePromise,
			timeoutPromise,
		] );

		if ( tokenResult.status === 'OK' ) {
			const token = tokenResult.token;
			const cardBrand = tokenResult.details.card.brand || '';

			// Convert accepted credit cards into the Square SDK card brands
			const acceptedBrands = (
				SquareConfig.availableCardTypes || []
			).map( ( type ) => cardTypeMapping[ type ] );

			// Check if the card brand is accepted
			if ( ! acceptedBrands.includes( cardBrand ) ) {
				logPaymentError(
					'The card brand ' + cardBrand + ' is not accepted.'
				);
				jQuery( '#payment-loader' ).hide();
				return false;
			}

			// Attach the token to the form (or My Account form)
			if ( SquareConfig.context === 'account' ) {
				attachTokenToMyAccountForm( token );
			} else {
				attachTokenToForm( token );
			}

			// For My Account, perform buyer verification with STORE intent
			if ( SquareConfig.context === 'account' ) {
				try {
					const user = SquareConfig.customerData || {};
					const accountVerificationDetails = {
						billingContact: {
							familyName: user.lastName || '',
							givenName: user.firstName || '',
							email: user.email || '',
						},
						intent: 'STORE',
					};
					const verificationResult = await payments.verifyBuyer(
						token,
						accountVerificationDetails
					);
					if ( verificationResult && verificationResult.token ) {
						// Add verification token to the form
						jQuery(
							'#add_payment_method input[name="square_verification_token"]'
						).remove();
						jQuery( '<input>' )
							.attr( {
								type: 'hidden',
								name: 'square_verification_token',
								value: verificationResult.token,
							} )
							.prependTo( '#add_payment_method' );
					}
				} catch ( verifyError ) {
					console.warn(
						'Buyer verification skipped for My Account:',
						verifyError
					);
				}
				jQuery( '#payment-loader' ).hide();
				return true;
			}

			// Otherwise, verify buyer
			// Use order billing data if available (for pay-for-order pages), otherwise get from form fields
			const billingData = SquareConfig.orderBillingData || {
				familyName: jQuery( '#billing_last_name' ).val() || '',
				givenName: jQuery( '#billing_first_name' ).val() || '',
				email: jQuery( '#billing_email' ).val() || '',
				phone: jQuery( '#billing_phone' ).val() || '',
				country: jQuery( '#billing_country' ).val() || '',
				region: jQuery( '#billing_state' ).val() || '',
				city: jQuery( '#billing_city' ).val() || '',
				postalCode: jQuery( '#billing_postcode' ).val() || '',
				addressLines: [
					jQuery( '#billing_address_1' ).val(),
					jQuery( '#billing_address_2' ).val(),
				].filter( Boolean ),
			};

			// Check if billing data is empty/incomplete - skip verification if so
			const hasBillingData =
				billingData.email ||
				billingData.givenName ||
				billingData.familyName;

			if ( ! hasBillingData ) {
				// Skip verification if no billing data available
				console.log(
					'Skipping buyer verification - no billing data available'
				);
				jQuery( '#payment-loader' ).hide();
				return true;
			}

			const orderTotal = creditCardPaymentRequest.total.amount;
			const verificationDetails = buildVerificationDetails(
				billingData,
				token,
				orderTotal
			);

			const verificationResult = await payments.verifyBuyer(
				token,
				verificationDetails
			);

			if ( verificationResult.token ) {
				attachVerificationTokenToForm( verificationResult.token );
				jQuery( '#payment-loader' ).hide();
				return true;
			}
			logPaymentError( 'Buyer verification failed.' );
			jQuery( '#payment-loader' ).hide();
			clearStoredTokens();
			return false;
		}
		const errorMsg = tokenResult.errors
			? tokenResult.errors
					.map(
						( error ) =>
							error.message || error.field || 'Unknown error'
					)
					.join( ', ' )
			: 'Unknown error';
		console.error( 'Tokenization failed:', tokenResult );
		logPaymentError( 'Payment validation failed: ' + errorMsg );
		jQuery( '#payment-loader' ).hide();
		clearStoredTokens();
		return false;
	} catch ( e ) {
		console.error( 'Payment processing error:', e );
		const userMessage =
			e.message === 'Tokenization timeout'
				? 'Payment processing timed out. Please try again.'
				: 'An error occurred during payment: ' +
				  ( e.message || 'Unknown error' );
		logPaymentError( userMessage );
		jQuery( '#payment-loader' ).hide();
		clearStoredTokens();
		return false;
	}
}

// Helper function to reset card form
function resetCardForm() {
	if (
		window.squareCard &&
		typeof window.squareCard.destroy === 'function'
	) {
		try {
			window.squareCard.destroy();
		} catch ( e ) {
			console.warn( 'Error destroying card instance:', e );
		}
	}
	window.squareCard = null;
	window.cardInitializationInProgress = false;
}

// Reset Square state on WooCommerce checkout errors so a fresh nonce is created
jQuery( function ( $ ) {
	$( document.body ).on( 'checkout_error', function () {
		try {
			console.log(
				'checkout_error: Clearing payment tokens and resetting card form'
			);
			if ( typeof window.clearStoredTokens === 'function' ) {
				window.clearStoredTokens();
			}
			// Remove any hidden token fields that might have been added
			[
				'#squaresync_payment_token',
				'#square_verification_token',
				'#squaresync_source_id',
				'input[name="square_payment_token"]',
				'input[name="square_verification_token"]',
			].forEach( function ( sel ) {
				$( sel ).remove();
			} );
			resetCardForm();
			$( '#payment-loader' ).hide();
		} catch ( e ) {
			console.warn( 'Error during checkout_error handling:', e );
		}
	} );

	// Additional safety: Clear tokens when WooCommerce validation fails
	// This handles cases where checkout_error might not fire
	$( document.body ).on( 'checkout_error updated_checkout', function () {
		// Only clear if we detect error messages
		if (
			$(
				'.woocommerce-error, .woocommerce-NoticeGroup-checkout .woocommerce-error'
			).length
		) {
			const method = $( 'input[name="payment_method"]:checked' ).val();
			if ( method === 'squaresync_credit' ) {
				console.log(
					'Error notices detected - ensuring tokens are cleared for retry'
				);
				if ( typeof window.clearStoredTokens === 'function' ) {
					window.clearStoredTokens();
				}
				$(
					'input[name="square_payment_token"], input[name="square_verification_token"]'
				).remove();
				$( '#payment-loader' ).hide();
			}
		}
	} );
} );
