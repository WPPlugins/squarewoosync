jQuery(document).ready(function($) {
    'use strict';
    if (typeof Square === 'undefined' || typeof SquareConfig === 'undefined') return;

    const appId = SquareConfig.applicationId;
    const locationId = SquareConfig.locationId;
    const payments = Square.payments(appId, locationId);

    async function initializeCard(payments) {
        const card = await payments.card();
        await card.attach('#card-container');
        return card;
    }

    async function initializeGooglePay(payments) {
        const paymentRequest = payments.paymentRequest({
            countryCode: SquareConfig.countryCode,
            currencyCode: SquareConfig.currency,
            total: {
                amount: SquareConfig.total.toString(),
                label: 'Total',
            },
        });

        const googlePay = await payments.googlePay(paymentRequest);
        await googlePay.attach('#google-pay-button');
        return googlePay;
    }


    async function tokenize(paymentMethod) {
        const tokenResult = await paymentMethod.tokenize();
        if (tokenResult.status === 'OK') {
            return tokenResult.token;
        } else {
            let errorMessage = `Tokenization failed with status: ${tokenResult.status}`;
            if (tokenResult.errors) {
                errorMessage += ` and errors: ${JSON.stringify(tokenResult.errors)}`;
            }
            throw new Error(errorMessage);
        }
    }

    async function verifyBuyer(payments, token) {
        const verificationDetails = {
            amount: SquareConfig.total.toString(),
            billingContact: {
                givenName: 'John',
                familyName: 'Doe',
                email: 'john.doe@square.example',
                phone: '3214563987',
                addressLines: ['123 Main Street', 'Apartment 1'],
                city: 'London',
                state: 'LND',
                countryCode: SquareConfig.countryCode,
            },
            currencyCode: SquareConfig.currency,
            intent: 'CHARGE',
        };

        const verificationResults = await payments.verifyBuyer(token, verificationDetails);
        return verificationResults.token;
    }

    async function createPayment(token, verificationToken) {
        const body = JSON.stringify({
            locationId: locationId,
            sourceId: token,
            verificationToken: verificationToken,
            idempotencyKey: window.crypto.randomUUID(),
        });

        const paymentResponse = await fetch('/payment', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body,
        });

        if (paymentResponse.ok) {
            return paymentResponse.json();
        }

        const errorBody = await paymentResponse.text();
        throw new Error(errorBody);
    }

    function displayPaymentResults(status) {
        const statusContainer = $('#payment-status-container');
        if (status === 'SUCCESS') {
            statusContainer.removeClass('is-failure').addClass('is-success');
        } else {
            statusContainer.removeClass('is-success').addClass('is-failure');
        }
        statusContainer.css('visibility', 'visible');
    }

    async function handlePaymentMethodSubmission(event, paymentMethod) {
        event.preventDefault();
        const button = $('form.checkout').find(':submit');
        button.prop('disabled', true);
        try {
            const token = await tokenize(paymentMethod);
            const verificationToken = await verifyBuyer(payments, token);
            const paymentResults = await createPayment(token, verificationToken);
            displayPaymentResults('SUCCESS');
            console.debug('Payment Success', paymentResults);
        } catch (e) {
            button.prop('disabled', false);
            displayPaymentResults('FAILURE');
            console.error(e.message);
        }
    }

    async function setupPayments() {
        const card = await initializeCard(payments);
        const googlePay = await initializeGooglePay(payments);
 

        $('form.checkout').on('checkout_place_order_custom_square_gateway', async function(event) {
            event.preventDefault();
            await handlePaymentMethodSubmission(event, card);
        });

        $('#google-pay-button').on('click', async function(event) {
            await handlePaymentMethodSubmission(event, googlePay);
        });

 
    }

    setupPayments();
});