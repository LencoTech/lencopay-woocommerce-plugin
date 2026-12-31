<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Tells WordPress about new versions, which it then offers like any other plugin update.
 * The address comes from the plugin's Update URI header.
 */
class WC_Lenco_Updater {

    const UPDATE_FILE    = 'https://plugins.lenco.co/woocommerce/update.json';
    const RELEASES       = 'https://github.com/LencoTech/lencopay-woocommerce-plugin/releases';
    const PACKAGE_PREFIX = 'https://github.com/LencoTech/lencopay-woocommerce-plugin/releases/download/';
    /** The folder inside every release's ZIP. WordPress installs an update there. */
    const FOLDER = 'lencopay-woocommerce-plugin-main';

    private $plugin_file;

    /**
     * @param string $plugin_file The plugin's file as WordPress names it: folder/file.php.
     */
    public function __construct( string $plugin_file ) {
        $this->plugin_file = $plugin_file;
    }

    public function register(): void {
        add_filter( 'update_plugins_plugins.lenco.co', array( $this, 'check' ), 10, 3 );
    }

    /**
     * @param array|false $update
     * @return array|false
     */
    public function check( $update, array $plugin_data, string $plugin_file ) {
        if ( $plugin_file !== $this->plugin_file ) {
            return $update;
        }

        $latest = $this->fetch_update_file();
        if ( null === $latest ) {
            return $update;
        }

        $offer = array(
            'version' => $latest['version'],
            // In another folder, the update would sit beside this copy instead of replacing it. The merchant sees
            // that there is a new version and installs it by hand.
            'package' => dirname( $plugin_file ) === self::FOLDER ? $latest['package'] : '',
            'url'     => self::RELEASES,
        );
        if ( isset( $latest['url'] ) && is_string( $latest['url'] ) && 0 === strpos( $latest['url'], self::RELEASES . '/' ) ) {
            $offer['url'] = $latest['url'];
        }
        foreach ( array( 'tested', 'requires_php' ) as $field ) {
            if ( isset( $latest[ $field ] ) && $this->is_version( $latest[ $field ] ) ) {
                $offer[ $field ] = $latest[ $field ];
            }
        }
        return $offer;
    }

    /**
     * Returns null unless the file names a version and a ZIP from Lenco's own releases.
     */
    private function fetch_update_file(): ?array {
        $response = wp_safe_remote_get( self::UPDATE_FILE, array(
            'timeout'             => 5,
            'redirection'         => 0,
            'limit_response_size' => 10 * KB_IN_BYTES,
            // WordPress would add the store's address.
            'user-agent'          => 'LencoPay-WooCommerce/' . lenco_plugin_version(),
        ) );
        if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
            return null;
        }

        $latest = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! isset( $latest['version'], $latest['package'] ) || ! $this->is_version( $latest['version'] ) ) {
            return null;
        }
        return $this->is_our_package( $latest['package'] ) ? $latest : null;
    }

    private function is_version( $value ): bool {
        return is_string( $value ) && 1 === preg_match( '/^\d+(\.\d+){1,3}\z/', $value );
    }

    private function is_our_package( $value ): bool {
        return is_string( $value )
            && 0 === strpos( $value, self::PACKAGE_PREFIX )
            && 1 === preg_match( '#^v[0-9.]+/[A-Za-z0-9_-]+\.zip\z#', substr( $value, strlen( self::PACKAGE_PREFIX ) ) );
    }
}
