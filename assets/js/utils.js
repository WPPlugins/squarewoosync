// utils.js - Optimized with better error handling and caching

let paymentRequestRef = null; // This replaces the useRef in React
let paymentRequest = null; // This replaces the useState in React
let lastPaymentRequestHash = null; // Cache key for payment request
let ajaxRequestCache = {}; // Cache for AJAX responses
const CACHE_DURATION = 5000; // 5 seconds cache duration

async function initPaymentRequest( payments, needsShipping, couponApplied ) {
	if ( ! payments ) {
		console.error(
			'Payments object is required to create payment request.'
		);
		return null;
	}

	// Get the selected payment method from WooCommerce
	const selectedPaymentMethod = jQuery(
		'input[name="payment_method"]:checked'
	).val();
	const selectedShippingMethod = jQuery(
		'input[name="shipping_method[0]"]:checked'
	).val();

	// Ensure we are only processing if the selected method is Google Pay or Apple Pay
	if ( selectedPaymentMethod !== 'squaresync_credit' ) {
		return null;
	}

	// Create cache key based on current state
	const cacheKey = `${ needsShipping }-${ couponApplied }-${ selectedPaymentMethod }-${ selectedShippingMethod }`;

	// Check if we can reuse the existing payment request
	if ( lastPaymentRequestHash === cacheKey && paymentRequestRef ) {
		return paymentRequestRef;
	}

	// Fetch and create or update the payment request
	try {
		const __paymentRequestJson = await getPaymentRequest();
		try {
			const __paymentRequestObject = JSON.parse( __paymentRequestJson );
			// The server already returns the correct structure:
			// lineItems (products, pre-tax) + taxLineItems + shippingOptions,
			// summing to total. Pass it through unchanged.
			if ( __paymentRequestObject ) {
				// Always request billing contact for Apple Pay / Google Pay
				__paymentRequestObject.requestBillingContact = true;

				// Check if wallet shipping collection is enabled (default: yes)
				const walletCollectShipping =
					SquareConfig.walletCollectShipping !== 'no';

				// Always set shipping flags if shippingOptions exist (from PHP) or needsShipping is true
				// but only if wallet shipping collection is enabled
				if (
					walletCollectShipping &&
					( needsShipping ||
						( __paymentRequestObject.shippingOptions &&
							__paymentRequestObject.shippingOptions.length >
								0 ) )
				) {
					__paymentRequestObject.requestShippingAddress = true;
					__paymentRequestObject.requestShippingContact = true; // Required for Apple Pay
				} else if ( ! walletCollectShipping ) {
					// When shipping collection is disabled, don't request from wallet
					__paymentRequestObject.requestShippingAddress = false;
					__paymentRequestObject.requestShippingContact = false;
				}
			}

			if ( ! paymentRequestRef ) {
				// Create a new payment request
				paymentRequestRef = payments.paymentRequest(
					__paymentRequestObject
				);
				paymentRequest = paymentRequestRef; // Set state
			} else {
				// Update the existing payment request
				paymentRequestRef.update( __paymentRequestObject );
			}

			lastPaymentRequestHash = cacheKey; // Update cache key
			return paymentRequestRef; // Return the created/updated payment request
		} catch ( error ) {
			console.error(
				'Failed to create or update payment request:',
				error
			);
			return null;
		}
	} catch ( error ) {
		console.error(
			'Error fetching payment request from the server:',
			error
		);
		return null;
	}
}

function getPaymentRequest() {
	return new Promise( ( resolve, reject ) => {
		const data = {
			context: SquareConfig.context,
			security: SquareConfig.paymentRequestNonce,
			is_pay_for_order_page: false,
		};

		// Check if we have a recent cached response
		const cacheKey = 'payment_request';
		const cachedData = ajaxRequestCache[ cacheKey ];
		if (
			cachedData &&
			Date.now() - cachedData.timestamp < CACHE_DURATION
		) {
			resolve( cachedData.data );
			return;
		}

		jQuery.ajax( {
			url: SquareConfig.ajax_url,
			type: 'POST',
			timeout: 10000, // 10 second timeout
			data: {
				action: 'get_payment_request', // Your PHP handler action
				...data, // Spread the data into the request
			},
			success( response ) {
				if ( response.success ) {
					// Cache the successful response
					ajaxRequestCache[ cacheKey ] = {
						data: response.data,
						timestamp: Date.now(),
					};
					resolve( response.data ); // Resolve with the data
				} else {
					reject( response.data || 'Unknown error' ); // Reject with the error data
				}
			},
			error( xhr, status, error ) {
				const errorMsg =
					status === 'timeout'
						? 'Request timed out. Please check your connection.'
						: 'Error occurred: ' +
						  ( error || xhr.statusText || 'Unknown error' );
				reject( errorMsg );
			},
		} );
	} );
}

async function getAjaxUrl( action ) {
	return SquareConfig.wc_ajax_url.replace(
		'%%endpoint%%',
		`square_digital_wallet_${ action }`
	);
}

async function recalculateTotals( data ) {
	return new Promise( ( resolve, reject ) => {
		// Use WC AJAX endpoint (same as blocks checkout) for proper cart session handling
		const wcAjaxUrl = SquareConfig.wc_ajax_url.replace(
			'%%endpoint%%',
			'square_digital_wallet_recalculate_totals'
		);
		jQuery.ajax( {
			url: wcAjaxUrl,
			type: 'POST',
			data,
			success( response ) {
				if ( response.success ) {
					resolve( response.data ); // Resolve with the data
				} else {
					reject( response.data ); // Reject with the error data
				}
			},
			error( xhr, status, error ) {
				reject( 'Error occurred: ' + ( error || xhr.statusText ) );
			},
		} );
	} );
}

async function handleShippingAddressChanged( shippingContact ) {
	const data = {
		context: 'checkout',
		shipping_contact: shippingContact,
		security: SquareConfig.recalculate_totals_nonce,
		is_pay_for_order_page: 'false',
	};

	try {
		const response = await recalculateTotals( data );
		return response;
	} catch ( error ) {
		console.error( 'Error recalculating totals:', error );
		// Return empty shipping options on error
		return {
			shippingOptions: [],
		};
	}
}

/**
 * Handle shipping option changed event for Apple Pay / Google Pay.
 * Recalculates totals and returns updated data to the wallet.
 *
 * @param {Object} option
 *                        Example: { amount: "15.00", id: "flat_rate:1", label: "Flat rate" }
 * @return {Object} Updated lineItems, shippingOptions, and total
 */
async function handleShippingOptionChanged( option ) {
	// Store the selected shipping option for later use
	if ( option && option.id ) {
		window._selectedShippingOption = option;
	}

	const data = {
		context: 'checkout',
		shipping_option: option.id,
		security: SquareConfig.recalculate_totals_nonce,
		is_pay_for_order_page: 'false',
	};

	try {
		const response = await recalculateTotals( data );
		// Return updated totals to Apple Pay / Google Pay
		return response;
	} catch ( error ) {
		console.error( 'Error recalculating totals:', error );
		// Return empty response on error
		return {};
	}
}

function attachTokenToForm( token ) {
	// CRITICAL: Remove any existing payment tokens BEFORE adding the new one
	// This prevents duplicate hidden inputs where the browser might submit the old token
	jQuery( 'input[name="square_payment_token"]' ).remove();

	// Handle both checkout and pay-for-order forms
	const $form = jQuery( 'form.checkout, form#order_review' );
	jQuery( '<input>' )
		.attr( {
			type: 'hidden',
			name: 'square_payment_token',
			value: token,
		} )
		.prependTo( $form );
}

function attachTokenToMyAccountForm( token ) {
	// Remove any existing payment token first
	jQuery( '#add_payment_method input[name="square_payment_token"]' ).remove();

	jQuery( '<input>' )
		.attr( {
			type: 'hidden',
			name: 'square_payment_token',
			value: token,
		} )
		.prependTo( '#add_payment_method' );
}

function attachVerificationTokenToForm( verificationToken ) {
	// CRITICAL: Remove any existing verification tokens BEFORE adding the new one
	jQuery( 'input[name="square_verification_token"]' ).remove();

	// Handle both checkout and pay-for-order forms
	const $form = jQuery( 'form.checkout, form#order_review' );
	jQuery( '<input>' )
		.attr( {
			type: 'hidden',
			name: 'square_verification_token',
			value: verificationToken,
		} )
		.prependTo( $form );
}

// Function to check if shipping is required
function checkNeedsShipping() {
	return new Promise( ( resolve, reject ) => {
		// Check cache first
		const cacheKey = 'needs_shipping';
		const cachedData = ajaxRequestCache[ cacheKey ];
		if (
			cachedData &&
			Date.now() - cachedData.timestamp < CACHE_DURATION * 2
		) {
			resolve( cachedData.data );
			return;
		}

		jQuery.ajax( {
			url: SquareConfig.ajax_url, // WooCommerce AJAX URL
			type: 'POST',
			timeout: 5000, // 5 second timeout
			data: {
				action: 'get_needs_shipping', // Action defined in your PHP class
			},
			success( response ) {
				if ( response.success ) {
					// Cache the response
					ajaxRequestCache[ cacheKey ] = {
						data: response.data.needs_shipping,
						timestamp: Date.now(),
					};
					resolve( response.data.needs_shipping );
				} else {
					reject( 'Failed to retrieve shipping information.' );
				}
			},
			error( xhr, status, error ) {
				const errorMsg =
					status === 'timeout'
						? 'Request timed out'
						: 'Error occurred: ' + ( error || 'Unknown error' );
				reject( errorMsg );
			},
		} );
	} );
}

// Utility function to log payment errors to a specific container
function logPaymentError( message ) {
	const paymentStatusContainer = document.getElementById(
		'payment-status-container'
	);
	if ( paymentStatusContainer ) {
		// Clear any previous errors
		paymentStatusContainer.innerHTML = '';

		// Create error message element
		const errorMessage = document.createElement( 'p' );
		errorMessage.classList.add( 'payment-error-message' ); // Add a CSS class for styling
		errorMessage.textContent = message;

		// Append error message to the container
		paymentStatusContainer.appendChild( errorMessage );

		// Auto-clear error message after 10 seconds
		setTimeout( () => {
			if ( paymentStatusContainer.contains( errorMessage ) ) {
				paymentStatusContainer.removeChild( errorMessage );
			}
		}, 10000 );
	} else {
		console.error( 'Payment status container not found.' );
	}
}

function buildVerificationDetails( billingData, token, total ) {
	return {
		intent: 'CHARGE',
		amount: total,
		currencyCode: SquareConfig.currency,
		billingContact: billingData, // Use the prepared billing contact details
		token,
	};
}

function clearStoredTokens() {
	// Remove hidden token fields if they exist
	jQuery( 'input[name="square_payment_token"]' ).remove();
	jQuery( 'input[name="square_verification_token"]' ).remove();
}

// Clear cache on checkout update
jQuery( document.body ).on( 'updated_checkout', function () {
	ajaxRequestCache = {};
	lastPaymentRequestHash = null;
} );

/**
 * Returns the current payment request grand total as a string (e.g. "42.50").
 *
 * This is the SAME VAT-inclusive total the Square paymentRequest was built from
 * (and that Afterpay/Clearpay creates its checkout with), so it must be used as
 * the verifyBuyer CHARGE amount. Using a stale/zero value causes Square to throw
 * "Amount on the request does not match the checkout amount" at completion.
 *
 * Reads the cached server payment-request JSON populated by getPaymentRequest();
 * falls back to a fresh fetch, then to SquareConfig.orderTotal.
 *
 * @return {Promise<string>} The grand total amount, formatted to 2 decimals.
 */
async function getPaymentRequestTotal() {
	try {
		const json = await getPaymentRequest();
		const obj = typeof json === 'string' ? JSON.parse( json ) : json;
		const amount = obj && obj.total && obj.total.amount;
		if ( amount !== undefined && amount !== null && amount !== '' ) {
			return String( amount );
		}
	} catch ( e ) {
		console.error( 'Could not read payment request total:', e );
	}
	return SquareConfig.orderTotal || '0.00';
}

// Expose functions to global scope for wallets.js to access
window.handleShippingAddressChanged = handleShippingAddressChanged;
window.handleShippingOptionChanged = handleShippingOptionChanged;
window.initPaymentRequest = initPaymentRequest;
window.recalculateTotals = recalculateTotals;
window.checkNeedsShipping = checkNeedsShipping;
window.getPaymentRequestTotal = getPaymentRequestTotal;
