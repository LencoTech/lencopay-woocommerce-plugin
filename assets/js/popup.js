( function () {
    var data = window.lenco_popup;
    var box = document.getElementById( 'lenco-popup' );
    if ( ! data || ! box ) {
        return;
    }

    var message = box.querySelector( '.lenco-popup-message' );
    var button = box.querySelector( 'button' );
    var finished = false;

    function show( text, canRetry ) {
        message.textContent = text;
        button.hidden = ! canRetry;
    }

    function confirm( paymentId, attemptsLeft ) {
        var body = new URLSearchParams( {
            order_id: data.orderId,
            key: data.orderKey,
            payment_id: paymentId
        } );

        // keepalive lets the request finish even if the customer closes the page.
        window.fetch( data.confirmUrl, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } )
            .then( function ( response ) {
                return response.json();
            } )
            .then( function ( reply ) {
                if ( reply.success ) {
                    window.location.href = reply.data.redirect;
                } else {
                    show( reply.data.canRetry ? data.messages.unpaid : data.messages.unconfirmed, reply.data.canRetry );
                }
            } )
            .catch( function () {
                if ( attemptsLeft > 0 ) {
                    window.setTimeout( confirm, 3000, paymentId, attemptsLeft - 1 );
                } else {
                    show( data.messages.unconfirmed, false );
                }
            } );
    }

    // Each attempt needs a new reference, which only the server creates.
    button.addEventListener( 'click', function () {
        window.location.reload();
    } );

    if ( ! window.LencoPay ) {
        show( data.messages.unavailable, true );
        return;
    }

    window.LencoPay.getPaid( {
        key: data.key,
        reference: data.reference,
        email: data.email,
        amount: data.amount,
        currency: data.currency,
        channels: data.channels.length ? data.channels : undefined,
        onSuccess: function ( payment ) {
            finished = true;
            show( data.messages.confirming, false );
            confirm( payment.id, 3 );
        },
        onConfirmationPending: function () {
            finished = true;
            show( data.messages.pending, false );
        },
        onClose: function () {
            if ( ! finished ) {
                show( data.messages.closed, true );
            }
        }
    } );
}() );
