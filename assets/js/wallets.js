async function initWalletPayments(
    payments,
    walletPaymentRequest,
    needsShipping,
    couponApplied
) {
    if (!payments) {
        console.error("Payments object is required for wallet payments.");
        return;
    }

    // Initialize or reinitialize wallet buttons with updated payment request
    async function reinitializeWalletButtons() {
        const updatedWalletPaymentRequest = await initPaymentRequest(
            payments,
            needsShipping,
            couponApplied
        );

        if (updatedWalletPaymentRequest) {
            await attachWalletButtons(updatedWalletPaymentRequest, payments, needsShipping, couponApplied);
        }
    }

    // Attach initial wallet buttons on page load
    if (walletPaymentRequest) {
        await attachWalletButtons(walletPaymentRequest, payments, needsShipping, couponApplied);
    }
    reinitializeWalletButtons() 
    // // Reinitialize wallet buttons whenever cart totals update
    // jQuery(document.body).on(
    //     "wc_cart_totals_updated updated_shipping_method applied_coupon removed_coupon updated_checkout",
    //     async function () {
    //         await reinitializeWalletButtons();  // Reinitialize when any cart updates occur
    //     }
    // );
}

async function attachWalletButtons(paymentRequest, payments, needsShipping, couponApplied) {
    // Common function to handle wallet tokenization and verification
    async function handleTokenizationAndVerification(walletInstance, walletType) {
      try {
        const tokenResult = await walletInstance.tokenize();
  
        if (tokenResult.status === "OK") {
          attachTokenToForm(tokenResult.token);
  
          // Extract shipping details from tokenResult
          const shippingDetails = tokenResult.details.shipping.contact;
  
          // Ensure the "Ship to a different address" checkbox is checked
          const shipToDifferentAddressCheckbox = jQuery("#ship-to-different-address-checkbox");
          if (!shipToDifferentAddressCheckbox.is(":checked")) {
            shipToDifferentAddressCheckbox.prop("checked", true);
            jQuery("div.shipping_address").show(); // Ensure the shipping fields are visible
          }
  
          // Update WooCommerce form fields with shipping info
          updateWooCommerceShippingFields(shippingDetails);
  
          jQuery("form.checkout").trigger("submit");
        } else {
          clearStoredTokens();
          if (tokenResult.status !== "Cancel") {
            logPaymentError(`${walletType} tokenization failed: ${JSON.stringify(tokenResult.errors)}`);
          }
        }
      } catch (error) {
        clearStoredTokens();
        logPaymentError(`${walletType} tokenization or verification error: ${error.message}`);
      }
    }
  
    // Apple Pay Initialization or Update
    if (SquareConfig.applePayEnabled === "yes") {
      try {
        const applePayButtonContainer = document.querySelector("#apple-pay-button");
        if (applePayButtonContainer) {
          applePayButtonContainer.style.display = "block";
  
          const applePayInstance = await payments.applePay(paymentRequest);
          jQuery("#apple-pay-button").off("click").on("click", async function (e) {
            e.preventDefault();
            await handleTokenizationAndVerification(applePayInstance, "Apple Pay");
          });
        }
      } catch (error) {
        console.error("Failed to initialize Apple Pay:", error);
      }
    }
  
    // Google Pay Initialization or Update
    if (SquareConfig.googlePayEnabled === "yes") {
      try {
        const googlePayButtonContainer = document.querySelector("#google-pay-button");
  
        // Check if the Google Pay button is already present by checking the element 'gpay-button-online-api-id'
        const googlePayButtonExists = document.querySelector("#gpay-button-online-api-id");
        
        if (googlePayButtonContainer && !googlePayButtonExists) {
          // Initialize the Google Pay instance
          const googlePayInstance = await payments.googlePay(paymentRequest);
  
          // Remove any existing click handler before attaching the new one
          jQuery("#google-pay-button").off("click").on("click", async function (e) {
            e.preventDefault();
            await handleTokenizationAndVerification(googlePayInstance, "Google Pay");
          });
  
          // Attach the Google Pay button
          await googlePayInstance.attach("#google-pay-button");
          googlePayButtonContainer.style.display = "block"; // Ensure the button is visible
        }
      } catch (error) {
        console.error("Failed to initialize Google Pay:", error);
      }
    }
  }
  

function updateWooCommerceShippingFields(shipping) {
    // Update shipping fields
    jQuery("#shipping_first_name").val(shipping.givenName);
    jQuery("#shipping_last_name").val(shipping.familyName);
    jQuery("#shipping_address_1").val(shipping.addressLines[0]);
    jQuery("#shipping_city").val(shipping.city);
    jQuery("#shipping_postcode").val(shipping.postalCode);
    jQuery("#shipping_state").val(shipping.state);
    jQuery("#shipping_country").val(shipping.countryCode);
    jQuery("#shipping_phone").val(shipping.phone);
}
