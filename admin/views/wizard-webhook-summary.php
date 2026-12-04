<?php
/**
 * Safe collection state in the wizard's optional webhook disclosure.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

$wizard_collection_label = ! $config['enabled']
	? __( 'Off', 'scalyn-mail-relay' )
	: ( $config['collecting'] ? __( 'On', 'scalyn-mail-relay' ) : __( 'Paused', 'scalyn-mail-relay' ) );
?>
<summary class="scalyn-api-webhook-summary">
	<strong><?php esc_html_e( 'Delivery and bounce evidence', 'scalyn-mail-relay' ); ?></strong>
	<span class="scalyn-wizard-badge"><?php esc_html_e( 'Optional', 'scalyn-mail-relay' ); ?></span>
	<span class="scalyn-wizard-badge"><?php echo esc_html( $wizard_collection_label ); ?></span>
	<span class="scalyn-api-webhook-description"><?php esc_html_e( 'Advanced. Collect provider delivery and bounce callbacks using dedicated webhook credentials.', 'scalyn-mail-relay' ); ?></span>
</summary>
