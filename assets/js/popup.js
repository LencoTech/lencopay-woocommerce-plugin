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
