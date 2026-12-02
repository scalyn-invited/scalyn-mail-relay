<?php
/**
 * API configuration actions, associated with the existing provider form.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="scalyn-api-actions">
	<?php if ( $can_manage ) : ?>
		<button type="submit" form="<?php echo esc_attr( $api_form_id ); ?>" class="button <?php echo $config['has_key'] && '' !== $config['from_email'] ? '' : 'button-primary'; ?>" data-saving-label="<?php esc_attr_e( 'Saving…', 'scalyn-mail-relay' ); ?>"><?php echo esc_html( $config['has_key'] && '' !== $config['from_email'] ? __( 'Save changes', 'scalyn-mail-relay' ) : $api_save_label ); ?></button>
	<?php endif; ?>
	<?php if ( $config['has_key'] && '' !== $config['from_email'] ) : ?>
		<a class="button button-primary" data-api-continue href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-wizard&step=' . $wizard_step ) ); ?>"><?php esc_html_e( 'Continue to verification', 'scalyn-mail-relay' ); ?></a>
	<?php endif; ?>
</div>
