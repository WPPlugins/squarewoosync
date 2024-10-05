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

  if (walletPaymentRequest) {
    await attachWalletButtons(walletPaymentRequest, payments); // Attach wallet buttons
  }

  jQuery(document.body).on(
    "wc_cart_totals_updated updated_shipping_method applied_coupon removed_coupon updated_checkout",
    async function () {
      const updatedWalletPaymentRequest = await initPaymentRequest(
        payments,
        needsShipping,
        couponApplied
      );
    }
  );
}

async function attachWalletButtons(paymentRequest, payments) {
  // Common function to handle wallet tokenization and verification
  async function handleTokenizationAndVerification(walletInstance, walletType) {
    try {
      const tokenResult = await walletInstance.tokenize();

      if (tokenResult.status === "OK") {
        attachTokenToForm(tokenResult.token);

        // Extract shipping details from tokenResult
        const shippingDetails = tokenResult.details.shipping.contact;

        // Ensure the "Ship to a different address" checkbox is checked
        const shipToDifferentAddressCheckbox = jQuery(
          "#ship-to-different-address-checkbox"
        );
        if (!shipToDifferentAddressCheckbox.is(":checked")) {
          shipToDifferentAddressCheckbox.prop("checked", true);
          jQuery("div.shipping_address").show(); // Ensure the shipping fields are visible
        }

        // Update WooCommerce form fields with shipping info
        updateWooCommerceShippingFields(shippingDetails);

        // Update WooCommerce shipping fields with shipping details from digital wallet
        if (shippingDetails) {
          jQuery('input[name="shipping_first_name"]').val(
            shippingDetails.givenName
          );
          jQuery('input[name="shipping_last_name"]').val(
            shippingDetails.familyName
          );
          jQuery('input[name="shipping_address_1"]').val(
            shippingDetails.addressLines[0]
          );
          jQuery('input[name="shipping_address_2"]').val(
            shippingDetails.addressLines[1] || ""
          );
          jQuery('input[name="shipping_city"]').val(shippingDetails.city);
          jQuery('input[name="shipping_postcode"]').val(
            shippingDetails.postalCode
          );
          jQuery('input[name="shipping_country"]').val(shippingDetails.country);
          jQuery('input[name="shipping_state"]').val(shippingDetails.region);
          jQuery('input[name="shipping_phone"]').val(shippingDetails.phone);
        }

        // Prepare verification details
        // const billingData = {
        //   familyName: jQuery("#billing_last_name").val(),
        //   givenName: jQuery("#billing_first_name").val(),
        //   email: jQuery("#billing_email").val(),
        //   phone: jQuery("#billing_phone").val(),
        //   country: jQuery("#billing_country").val(),
        //   region: jQuery("#billing_state").val(),
        //   city: jQuery("#billing_city").val(),
        //   postalCode: jQuery("#billing_postcode").val(),
        //   addressLines: [
        //     jQuery("#billing_address_1").val(),
        //     jQuery("#billing_address_2").val(),
        //   ].filter(Boolean),
        // };

        const orderTotal = paymentRequest.total.amount;
        // const verificationDetails = buildVerificationDetails(
        //   billingData,
        //   tokenResult.token,
        //   orderTotal
        // );

        // Verify buyer with the token and verification details
        // const verificationResult = await payments.verifyBuyer(
        //   tokenResult.token,
        //   verificationDetails
        // );
        jQuery("form.checkout").trigger("submit");
        // if (verificationResult.token) {
        //   attachVerificationTokenToForm(verificationResult.token);
        //   jQuery("form.checkout").trigger("submit");
        // } else {
        //   if (verificationResult.status !== "Cancel") {
        //     logPaymentError("Buyer verification failed");
        //   }
        // }
      } else {
        if (tokenResult.status !== "Cancel") {
          logPaymentError(
            `${walletType} tokenization failed: ${JSON.stringify(
              tokenResult.errors
            )}`
          );
        }
      }
    } catch (error) {
      logPaymentError(
        `${walletType} tokenization or verification error: ${error.message}`
      );
    }
  }

  if (SquareConfig.applePayEnabled === "yes") {
    try {
      // Initialize Apple Pay (no attach needed)
      const applePayInstance = await payments.applePay(paymentRequest);

      if (applePayInstance) {
        const applePayButtonContainer =
          document.querySelector("#apple-pay-button");
        applePayButtonContainer.style.display = "block";
        const color = "black";
        const type = "buy";

        if (type !== "plain") {
          const textElement = applePayButtonContainer.querySelector(".text");
          if (textElement) {
            textElement.innerText = `${type
              .charAt(0)
              .toUpperCase()}${type.slice(1)} with`;
          }
          applePayButtonContainer.classList.add(
            "squaresync-wallet-button-with-text"
          );
        }

        applePayButtonContainer.style.setProperty(
          "-apple-pay-button-type",
          type
        );
        applePayButtonContainer.style.setProperty(
          "-apple-pay-button-style",
          color
        );
        applePayButtonContainer.style.display = "inline-block";
        applePayButtonContainer.classList.add(
          `squaresync-wallet-button-${color}`
        );

        jQuery("#apple-pay-button").on("click", async function (e) {
          e.preventDefault();
          await handleTokenizationAndVerification(
            applePayInstance,
            "Apple Pay"
          );
        });
      }
    } catch (error) {
      console.error("Failed to initialize Apple Pay:", error);
    }
  }

  if (SquareConfig.googlePayEnabled === "yes") {
    try {
      // Initialize Google Pay
      const googlePayInstance = await payments.googlePay(paymentRequest);
      await googlePayInstance.attach("#google-pay-button");

      jQuery("#google-pay-button").on("click", async function (e) {
        e.preventDefault();
        await handleTokenizationAndVerification(
          googlePayInstance,
          "Google Pay"
        );
      });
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
