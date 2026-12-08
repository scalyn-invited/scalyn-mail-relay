<?php
/**
 * Report form, included only after the export capability gate.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

$start          = $end->modify( '-30 days' );
$report_presets = array(
	'week'   => array( __( 'Last 7 days', 'scalyn-mail-relay' ), $end->modify( '-7 days' ) ),
	'month'  => array( __( 'Last 30 days', 'scalyn-mail-relay' ), $start ),
	'this'   => array( __( 'This month', 'scalyn-mail-relay' ), $end->modify( 'first day of this month' )->setTime( 0, 0 ) ),
	'custom' => array( __( 'Custom', 'scalyn-mail-relay' ), null ),
);
?>
<div class="wrap scalyn-mail-relay scalyn-reports">
	<h1><?php esc_html_e( 'Reports', 'scalyn-mail-relay' ); ?></h1>
	<p class="scalyn-lead"><?php esc_html_e( 'Create a shareable snapshot of email activity, configuration health and diagnostic guidance.', 'scalyn-mail-relay' ); ?></p>
	<div class="scalyn-workspace-layout">
	<form class="scalyn-card scalyn-report-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<h2><?php esc_html_e( 'Build your report', 'scalyn-mail-relay' ); ?></h2>
		<p><?php esc_html_e( 'One combined operational report. Each download creates a new snapshot.', 'scalyn-mail-relay' ); ?></p>
		<input type="hidden" name="action" value="scalyn_export_report">
		<?php wp_nonce_field( 'scalyn_export_report' ); ?>
		<fieldset class="scalyn-form-section"><legend><?php esc_html_e( '1. Reporting period', 'scalyn-mail-relay' ); ?></legend>
		<p id="report-period-help">
		<?php
		// translators: %s: current WordPress timezone name.
		echo esc_html( sprintf( __( 'Choose a date and time using the calendar picker or keyboard. All times use site time (%s), not your device timezone. Start is inclusive; end is exclusive. Maximum period: 366 days. Historical timezone changes cannot be reconstructed.', 'scalyn-mail-relay' ), wp_timezone()->getName() ) );
		?>
		</p>
		<div class="scalyn-report-presets" role="group" aria-label="<?php esc_attr_e( 'Reporting period presets', 'scalyn-mail-relay' ); ?>" hidden>
			<?php foreach ( $report_presets as $preset_id => list( $label, $preset_start ) ) : ?>
				<button type="button" class="button" data-report-preset="<?php echo esc_attr( $preset_id ); ?>" data-start="<?php echo esc_attr( $preset_start ? $preset_start->format( 'Y-m-d\TH:i:s' ) : '' ); ?>" data-end="<?php echo esc_attr( $end->format( 'Y-m-d\TH:i:s' ) ); ?>" aria-pressed="<?php echo 'month' === $preset_id ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></button>
			<?php endforeach; ?>
		</div>
		<div class="scalyn-report-dates">
		<p><label for="report-start"><?php esc_html_e( 'Start', 'scalyn-mail-relay' ); ?></label><br><input id="report-start" name="start" type="datetime-local" required step="1" value="<?php echo esc_attr( $start->format( 'Y-m-d\TH:i:s' ) ); ?>" aria-describedby="report-period-help"></p>
		<p><label for="report-end"><?php esc_html_e( 'End (exclusive)', 'scalyn-mail-relay' ); ?></label><br><input id="report-end" name="end" type="datetime-local" required step="1" value="<?php echo esc_attr( $end->format( 'Y-m-d\TH:i:s' ) ); ?>" aria-describedby="report-period-help"></p>
		</div>
		</fieldset><fieldset class="scalyn-form-section"><legend><?php esc_html_e( '2. Provider scope', 'scalyn-mail-relay' ); ?></legend>
		<p><?php esc_html_e( 'Health scores and diagnostics always describe the whole site.', 'scalyn-mail-relay' ); ?></p>
		<div class="scalyn-report-options">
			<label><input type="radio" name="provider_scope" value="all" checked> <strong><?php esc_html_e( 'All providers', 'scalyn-mail-relay' ); ?></strong><small><?php esc_html_e( 'Every retained message', 'scalyn-mail-relay' ); ?></small></label>
			<label><input type="radio" name="provider_scope" value="unattributed"> <strong><?php esc_html_e( 'Unattributed mail', 'scalyn-mail-relay' ); ?></strong><small><?php esc_html_e( 'Mail without a recorded provider', 'scalyn-mail-relay' ); ?></small></label>
			<label><input type="radio" name="provider_scope" value="specific"> <strong><?php esc_html_e( 'Specific provider', 'scalyn-mail-relay' ); ?></strong><small><?php esc_html_e( 'Choose one provider', 'scalyn-mail-relay' ); ?></small></label>
		</div>
		<p><label for="report-provider"><?php esc_html_e( 'Provider (only for Specific provider)', 'scalyn-mail-relay' ); ?></label><br>
		<select id="report-provider" name="provider" aria-describedby="report-provider-help">
			<option value=""><?php esc_html_e( 'Choose a provider', 'scalyn-mail-relay' ); ?></option>
			<?php foreach ( $providers as $provider_id => $label ) : ?>
				<option value="<?php echo esc_attr( $provider_id ); ?>"><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select></p>
		<p id="report-provider-help"><?php esc_html_e( 'Choose a registered provider when using Specific provider scope. Health scores and diagnostics always describe the whole site, not only this provider.', 'scalyn-mail-relay' ); ?></p>
		</fieldset><fieldset class="scalyn-form-section"><legend><?php esc_html_e( '3. Format and privacy', 'scalyn-mail-relay' ); ?></legend>
		<div class="scalyn-report-options">
			<label><input type="radio" name="format" value="pdf" checked> <strong>PDF</strong><small><?php esc_html_e( 'Readable report for review and sharing', 'scalyn-mail-relay' ); ?></small></label>
			<label><input type="radio" name="format" value="csv"> <strong>CSV</strong><small><?php esc_html_e( 'Structured rows for spreadsheets', 'scalyn-mail-relay' ); ?></small></label>
			<label><input type="radio" name="format" value="json"> <strong>JSON</strong><small><?php esc_html_e( 'Nested data for technical analysis', 'scalyn-mail-relay' ); ?></small></label>
		</div>
		<p><?php esc_html_e( 'PDF provides a paginated report using the same snapshot and privacy selection. PDF labels are currently in English. CSV/JSON remain available for machine-readable data.', 'scalyn-mail-relay' ); ?></p>
		<p><?php esc_html_e( 'CSV uses path, type and value columns to preserve all report sections and distinguish missing values from zero. JSON preserves nested sections.', 'scalyn-mail-relay' ); ?></p>
		<p><label><input type="checkbox" name="references" value="1"> <?php esc_html_e( 'Include internal evidence identifiers for troubleshooting (row IDs and message/run/score UUIDs).', 'scalyn-mail-relay' ); ?></label></p>
		<p><?php esc_html_e( 'Identifiers are excluded by default. No format includes recipients, subjects, message bodies, credentials or raw diagnostic/provider responses. Reports still contain operational metadata; share them only with authorized people. Files download directly and are not stored by the plugin.', 'scalyn-mail-relay' ); ?></p>
		</fieldset>
		<div class="scalyn-report-footer"><?php submit_button( __( 'Download report', 'scalyn-mail-relay' ) ); ?></div>
	</form>
	<aside class="scalyn-report-sidebar" aria-labelledby="scalyn-report-guide">
		<section class="scalyn-card scalyn-context-panel">
		<h2 id="scalyn-report-guide"><?php esc_html_e( 'What is included', 'scalyn-mail-relay' ); ?></h2>
		<ul class="scalyn-checklist"><li><?php esc_html_e( 'Retained mail activity and recent failures', 'scalyn-mail-relay' ); ?></li><li><?php esc_html_e( 'Site-wide configuration health and trends', 'scalyn-mail-relay' ); ?></li><li><?php esc_html_e( 'Diagnostic findings and recommendations', 'scalyn-mail-relay' ); ?></li></ul>
		<p><?php esc_html_e( 'One combined operational report is available. Separate deliverability, audit and system report templates are not implemented.', 'scalyn-mail-relay' ); ?></p>
		</section>
		<section class="scalyn-card scalyn-report-sharing">
		<h3><?php esc_html_e( 'Before sharing', 'scalyn-mail-relay' ); ?></h3>
		<p><?php esc_html_e( 'Accepted does not mean delivered or placed in an inbox. Review coverage and evidence age before using a report to make decisions.', 'scalyn-mail-relay' ); ?></p>
		</section>
		<section class="scalyn-card">
			<h3><?php esc_html_e( 'Export history', 'scalyn-mail-relay' ); ?></h3>
			<p><?php esc_html_e( 'Audit History records export attempts, format and evidence-identifier choices. Downloaded copies remain under your control.', 'scalyn-mail-relay' ); ?></p>
		</section>
	</aside></div>
</div>
