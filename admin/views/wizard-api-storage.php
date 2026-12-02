<?php
/**
 * Credential storage guidance for the API wizard.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="scalyn-smtp-storage scalyn-api-storage">
	<strong><?php esc_html_e( 'Credentials are stored securely', 'scalyn-mail-relay' ); ?></strong>
	<p class="description"><?php esc_html_e( 'Credentials are protected automatically with a private key file outside the database. Back up WordPress files and database together; restores need the matching key. Credentials are never stored as plaintext.', 'scalyn-mail-relay' ); ?></p>
</div>
