<?php
/**
 * Read-only Audit History filters.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;
$defaults = array(
	'action'  => __( 'All actions', 'scalyn-mail-relay' ),
	'outcome' => __( 'All outcomes', 'scalyn-mail-relay' ),
	'source'  => __( 'All sources', 'scalyn-mail-relay' ),
);
?>
<?php if ( $errors ) : ?>
<div class="notice notice-error"><p><?php esc_html_e( 'Correct these filters to view results:', 'scalyn-mail-relay' ); ?></p><ul>
	<?php foreach ( $errors as $key => $message ) : ?>
	<li><a href="#audit-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $labels[ $key ] . ': ' . $message ); ?></a></li>
	<?php endforeach; ?>
</ul></div>
<?php endif; ?>
<form id="scalyn-audit-page-size-form" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
<input type="hidden" name="page" value="scalyn-mail-relay-audit">
<p><?php esc_html_e( 'All filters are optional. Dates use the site timezone.', 'scalyn-mail-relay' ); ?></p>
<div class="scalyn-audit-filter-grid">
<?php foreach ( $labels as $key => $label ) : ?>
	<?php if ( 'actor_id' === $key ) : ?>
	</div><details <?php if ( ! empty( $values['actor_id'] ) || ! empty( $values['correlation_id'] ) || isset( $errors['actor_id'] ) || isset( $errors['correlation_id'] ) ) : ?>open<?php endif; ?>><summary><?php esc_html_e( 'More filters', 'scalyn-mail-relay' ); ?></summary><div class="scalyn-audit-filter-grid">
	<?php endif; ?>
	<div><label for="audit-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
	<?php if ( isset( $options[ $key ] ) ) : ?>
	<select name="<?php echo esc_attr( $key ); ?>" id="audit-<?php echo esc_attr( $key ); ?>" <?php if ( isset( $errors[ $key ] ) ) : ?>aria-invalid="true" aria-describedby="audit-error-<?php echo esc_attr( $key ); ?>"<?php endif; ?>>
	<option value=""><?php echo esc_html( $defaults[ $key ] ); ?></option>
	<?php foreach ( $options[ $key ] as $option ) : ?>
	<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $values[ $key ] ?? '', $option ); ?>><?php echo esc_html( str_replace( '_', ' ', $option ) ); ?></option>
	<?php endforeach; ?></select>
	<?php else : ?>
	<input id="audit-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" type="<?php echo esc_attr( str_starts_with( $key, 'date_' ) && ! isset( $errors[ $key ] ) ? 'date' : 'text' ); ?>" value="<?php echo esc_attr( $values[ $key ] ?? '' ); ?>" <?php if ( 'actor_id' === $key ) : ?>inputmode="numeric"<?php endif; ?> <?php if ( isset( $errors[ $key ] ) ) : ?>aria-invalid="true" aria-describedby="audit-error-<?php echo esc_attr( $key ); ?>"<?php endif; ?>>
	<?php endif; ?>
	<?php if ( isset( $errors[ $key ] ) ) : ?><p id="audit-error-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $errors[ $key ] ); ?></p><?php endif; ?></div>
<?php endforeach; ?>
</div></details>
<p><label for="scalyn-audit-per-page"><?php esc_html_e( 'Records per page', 'scalyn-mail-relay' ); ?></label>
<select id="scalyn-audit-per-page" name="per_page">
<?php foreach ( $page_sizes as $size ) : ?><option value="<?php echo esc_attr( $size ); ?>" <?php selected( $per_page, $size ); ?>><?php echo esc_html( $size ); ?></option><?php endforeach; ?>
</select> <button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'scalyn-mail-relay' ); ?></button></p>
</form>
<?php if ( $filters && ! $errors ) : ?>
<p class="scalyn-audit-filter-summary"><?php esc_html_e( 'Showing events matching:', 'scalyn-mail-relay' ); ?>
<?php
$summary = array();
foreach ( $filters as $key => $value ) {
	$summary[] = $labels[ $key ] . ': ' . str_replace( '_', ' ', (string) $value );
}
echo esc_html( implode( '; ', $summary ) );
?>
</p>
<?php endif; ?>
<?php if ( $filters || $errors ) : ?><p><a href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear filters', 'scalyn-mail-relay' ); ?></a></p><?php endif; ?>
