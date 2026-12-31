( function ( registry, settings, element, htmlEntities ) {
    var data = settings.getSetting( 'lenco_data', {} );
    var title = htmlEntities.decodeEntities( data.title || '' );
    var createElement = element.createElement;

    function Label() {
        return createElement(
            'span',
            { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
            title,
            data.icon ? createElement( 'img', { src: data.icon, alt: '', style: { maxHeight: '24px' } } ) : null
        );
    }

    function Content() {
        return createElement( 'div', null, htmlEntities.decodeEntities( data.description || '' ) );
    }

    registry.registerPaymentMethod( {
        name: 'lenco',
        label: createElement( Label ),
        content: createElement( Content ),
        edit: createElement( Content ),
        canMakePayment: function () {
            return true;
        },
        ariaLabel: title,
        placeOrderButtonLabel: data.buttonText,
        supports: { features: data.supports || [] },
    } );
} )( window.wc.wcBlocksRegistry, window.wc.wcSettings, window.wp.element, window.wp.htmlEntities );
