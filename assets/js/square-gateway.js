jQuery(document).ready(function($) {
    if (typeof Square === 'undefined') return;

    const payments = Square.payments(SquareConfig.applicationId, SquareConfig.locationId);

    async function initializeCard(payments) {
        const cardContainer = document.getElementById('sq-card-container');
        if (!cardContainer) {
            console.error('The element #sq-card-container was not found');
            return;
        }

        const card = await payments.card();
        await card.attach('#sq-card-container');
        return card;
    }

    async function handleCardTokenization(card) {
        const cardResult = await card.tokenize();

        if (cardResult.status === 'OK') {
            $('#square_card_nonce').val(cardResult.token);
            $('form.checkout').submit();
        } else {
            let errorHtml = '';
            cardResult.errors.forEach(function(error) {
                errorHtml += '<li>' + error.message + '</li>';
            });
            $('.woocommerce-error, .woocommerce-message').remove();
            $('form.checkout').prepend('<ul class="woocommerce-error">' + errorHtml + '</ul>');
        }
    }

    async function setupCard() {
        const card = await initializeCard(payments);
        if (!card) {
            console.error('Card initialization failed');
            return;
        }

        $('form.checkout').on('checkout_place_order_custom_square_gateway', async function(e) {
            e.preventDefault();
            await handleCardTokenization(card);
        });
    }

    setupCard();
});
