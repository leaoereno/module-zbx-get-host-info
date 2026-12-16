<?php
/**
 * View: gethostinfo.autocomplete.php
 * layout: layout.json — saida JSON pura, sem wrapper de pagina do Zabbix.
 *
 * $data:
 *   string[] matches
 */
header('Content-Type: application/json');

echo json_encode([
	'matches' => $data['matches'] ?? []
]);
