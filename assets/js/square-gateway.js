let payments; // Declare a global variable for payments
let creditCardPaymentRequest;
let walletPaymentRequest;



(function (jQuery) {
  // Function to initialize Square payments
  async function initializeSquarePayments() {
    clearStoredTokens();

    if (typeof Square !== "undefined") {
      try {
        const applicationId = SquareConfig.applicationId;
        const locationId = SquareConfig.locationId;
        payments = await Square.payments(applicationId, locationId);

        if (!payments) {
          throw new Error("Square payments initialization failed.");
        }

        const needsShipping = await checkNeedsShipping();
        const couponApplied = false;

        walletPaymentRequest = await initPaymentRequest(
          payments,
          needsShipping,
          couponApplied
        );

        waitForForm("#payment-form, #payment", function () {
          initCreditCardPayment(payments, walletPaymentRequest);
          if (
            (SquareConfig.applePayEnabled === "yes" ||
              SquareConfig.googlePayEnabled === "yes") && SquareConfig.context !== 'account'
          ) {
            initWalletPayments(
              payments,
              walletPaymentRequest,
              needsShipping,
              couponApplied
            );
          }
        });
      } catch (error) {
        console.error("Error during initialization:", error);
      }
    } else {
      console.error("Square Web Payments SDK is not loaded.");
    }
  }

  // Wait for the payment form to be available before initializing payments
  function waitForForm(selector, callback, interval = 100) {
    const formCheck = setInterval(() => {
      if (jQuery(selector).length > 0) {
        clearInterval(formCheck);
        callback();
      }
    }, interval);
  }

  // Listen for payment method changes and reinitialize Square when 'squaresync_credit' is selected
  jQuery(document.body).on("wc_payment_method_selected wc_cart_totals_refreshed updated_checkout", function () {
    const selectedPaymentMethod = jQuery('input[name="payment_method"]:checked').val();

    if (selectedPaymentMethod === "squaresync_credit") {
      // Reinitialize Square payments when 'squaresync_credit' is selected
      initializeSquarePayments();
      toggleCardFields();
    }
  });

  jQuery(document).ready(function () {
    jQuery('form.checkout').on('change', 'input[name="payment_method"]', function () {
      const selectedPaymentMethod = jQuery('input[name="payment_method"]:checked').val();
      if (selectedPaymentMethod === "squaresync_credit") {
        initializeSquarePayments();
        toggleCardFields();
      }
    });
  });




  if (SquareConfig.context === 'account') {
    // Ensure initialization runs on page load
    jQuery(document).ready(function () {
      initializeSquarePayments();
    });
  }


  // Handle the place order button click
  let paymentInProgress = false;
  jQuery(document).on("click", "#place_order", function (e) {

    const selectedPaymentMethod = jQuery('input[name="payment_method"]:checked').val();

    if (selectedPaymentMethod === "squaresync_credit") {
      if (paymentInProgress) return;

      e.preventDefault();
      paymentInProgress = true;

      jQuery(document.body).trigger("checkout_place_order_squaresync_credit");
    }
  });

  // Process the credit card payment when the custom event is triggered
  jQuery(document.body).on("checkout_place_order_squaresync_credit", async function () {
    console.log('process')
    const success = await processCreditCardPayment(payments, paymentRequest);

    if (success) {
      paymentInProgress = false;
      if (SquareConfig.context === 'account') {
        jQuery("#add_payment_method").trigger("submit");
      } else {
        jQuery("form.checkout").trigger("submit");
      }
    } else {
      paymentInProgress = false;
      clearStoredTokens();
    }
  });

  // Clear stored tokens on payment error
  jQuery(document.body).on("checkout_error", function () {
    console.error("Payment error occurred.");
    clearStoredTokens(); // Clear stored tokens on payment failure
  });
})(jQuery);


// Function to toggle card fields visibility based on selected payment token
function toggleCardFields() {
  const savedPaymentToken = jQuery('input[name="wc-squaresync_credit-payment-token"]:checked').val();
  if (savedPaymentToken && savedPaymentToken !== 'new') {
    // Saved payment method selected, hide all card fields
    jQuery('#payment-form').hide();
    jQuery('.woocommerce-SavedPaymentMethods-saveNew').hide();
  } else {
    // New payment method selected, show all card fields
    jQuery('#payment-form').show();
    jQuery('.woocommerce-SavedPaymentMethods-saveNew').show();
  }
}

jQuery(document.body).on('change', 'input[name="wc-squaresync_credit-payment-token"]', function () {
  toggleCardFields(); // Add this line
  if (card) {
    card.recalculateSize()
  }
});

