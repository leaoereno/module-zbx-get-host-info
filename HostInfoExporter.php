<?php declare(strict_types = 1);

namespace Modules\GetHostInfo;

/**
 * Gera os arquivos de exportacao (CSV, XLSX, HTML autonomo e HTML para
 * impressao/"Salvar como PDF") a partir do mesmo array $info produzido por
 * HostInfoCollector::collectHostInfo() — o que a tela mostra e o que os
 * arquivos exportados contem sao sempre a mesma coisa.
 *
 * XLSX e montado a mao (zip + OOXML minimo, sem biblioteca externa) via
 * ZipArchive, usando "inline strings" por celula para nao precisar de uma
 * tabela de strings compartilhadas. PDF nao e gerado no servidor: a
 * exportacao "PDF" entrega uma pagina HTML otimizada para impressao que
 * dispara window.print() ao carregar — o usuario salva como PDF pelo
 * proprio navegador, sem depender de nenhuma biblioteca no servidor.
 */
class HostInfoExporter {

	// ------------------------------------------------------------------
	// Linhas de dados (fonte unica, compartilhada entre CSV, XLSX e HTML)
	// ------------------------------------------------------------------

	/**
	 * @return array Secoes do relatorio, cada uma com titulo e linhas; a
	 *               primeira linha de cada secao e sempre o cabecalho.
	 */
	private function sections(array $info): array {
		return [
			['title' => Lang::t('General'),   'rows' => $this->generalRows($info)],
			['title' => Lang::t('Macros'),    'rows' => $this->macroRows($info)],
			['title' => Lang::t('Inventory'), 'rows' => $this->inventoryRows($info)],
			['title' => Lang::t('Items'),     'rows' => $this->itemRows($info)],
			['title' => Lang::t('Triggers'),  'rows' => $this->triggerRows($info)]
		];
	}

	private function generalRows(array $info): array {
		$interfaces = implode('; ', array_map(function (array $if): string {
			$addr = $if['useip'] === 1 ? $if['ip'] : ($if['dns'] !== '' ? $if['dns'] : $if['ip']);

			return trim($if['type'].' '.$addr.($if['port'] !== '' ? ':'.$if['port'] : ''));
		}, $info['interfaces']));

		$tags = implode(', ', array_map(function (array $t): string {
			return $t['value'] !== '' ? $t['tag'].': '.$t['value'] : $t['tag'];
		}, $info['tags']));

		return [
			[Lang::t('Field'), Lang::t('Value')],
			[Lang::t('Host name'), $info['host']],
			[Lang::t('Display name'), $info['name']],
			[Lang::t('Status'), $info['status'] === 0 ? Lang::t('Monitored') : Lang::t('Not monitored')],
			[Lang::t('Maintenance'), $info['maintenance_status'] === 1 ? Lang::t('In maintenance') : Lang::t('None')],
			[Lang::t('Proxy'), $info['proxy'] ?? Lang::t('No proxy')],
			[Lang::t('Description'), $info['description']],
			[Lang::t('Interfaces'), $interfaces !== '' ? $interfaces : Lang::t('No interfaces')],
			[Lang::t('Groups'), implode(', ', $info['groups'])],
			[Lang::t('Templates'), implode(', ', array_column($info['templates'], 'name'))],
			[Lang::t('Tags'), $tags]
		];
	}

	private function macroRows(array $info): array {
		$rows = [[Lang::t('Macro'), Lang::t('Value'), Lang::t('Description')]];

		foreach ($info['macros'] as $m) {
			$rows[] = [
				$m['macro'],
				$m['is_secret'] ? '*** '.Lang::t('secret').' ***' : (string)$m['value'],
				$m['description']
			];
		}

		return $rows;
	}

	private function inventoryRows(array $info): array {
		$rows   = [[Lang::t('Field'), Lang::t('Value')]];
		$labels = HostInfoCollector::inventoryLabels();

		foreach ($info['inventory'] as $k => $v) {
			$rows[] = [Lang::t($labels[$k] ?? ucfirst(str_replace('_', ' ', $k))), $v];
		}

		return $rows;
	}

	private function itemRows(array $info): array {
		$rows = [[Lang::t('Name'), Lang::t('Key'), Lang::t('Delay'), Lang::t('History'), Lang::t('Trends'),
		          Lang::t('Status'), Lang::t('State'), Lang::t('Template'), Lang::t('Triggers')]];

		foreach ($info['items'] as $it) {
			$rows[] = [
				$it['name'],
				$it['key_'],
				$it['delay'],
				$it['history'],
				$it['trends'],
				$it['status'] === 0 ? Lang::t('Enabled') : Lang::t('Disabled'),
				$it['state'] === 0 ? Lang::t('Normal') : Lang::t('Not supported'),
				$it['template'] ?? Lang::t('Direct'),
				(string)$it['triggers_count']
			];
		}

		return $rows;
	}

	private function triggerRows(array $info): array {
		$rows = [[Lang::t('Name'), Lang::t('Severity'), Lang::t('Expression (expanded)'),
		          Lang::t('Status'), Lang::t('State'), Lang::t('Template')]];

		foreach ($info['triggers'] as $tr) {
			$rows[] = [
				$tr['description'],
				$tr['sev_name'] ?? ('P'.$tr['priority']),
				$tr['expression'],
				$tr['status'] === 0 ? Lang::t('Enabled') : Lang::t('Disabled'),
				$tr['state'] === 0 ? Lang::t('Normal') : Lang::t('Unknown'),
				$tr['template'] ?? Lang::t('Direct')
			];
		}

		return $rows;
	}

	// ------------------------------------------------------------------
	// CSV
	// ------------------------------------------------------------------

	public function toCsv(array $info): string {
		$lines   = [];
		$lines[] = $this->csvRow([Lang::t('Host info (read-only)').' - '.$info['host']]);
		$lines[] = $this->csvRow([]);

		foreach ($this->sections($info) as $section) {
			$lines[] = $this->csvRow(['## '.$section['title']]);
			foreach ($section['rows'] as $row) {
				$lines[] = $this->csvRow($row);
			}
			$lines[] = $this->csvRow([]);
		}

		// BOM UTF-8 + ';' como separador: abre corretamente no Excel em
		// locale PT-BR (onde ',' e separador decimal, nao de campo).
		return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
	}

	private function csvRow(array $fields): string {
		$out = [];
		foreach ($fields as $f) {
			$f = (string)$f;
			if (preg_match('/[";,\r\n]/', $f)) {
				$f = '"'.str_replace('"', '""', $f).'"';
			}
			$out[] = $f;
		}

		return implode(';', $out);
	}

	// ------------------------------------------------------------------
	// HTML (autonomo e impressao)
	// ------------------------------------------------------------------

	public function toStandaloneHtml(array $info): string {
		return $this->renderHtmlDocument($info, false);
	}

	public function toPrintableHtml(array $info): string {
		return $this->renderHtmlDocument($info, true);
	}

	private function renderHtmlDocument(array $info, bool $auto_print): string {
		$title = Lang::t('Host info (read-only)').' - '.$info['host'];

		$body = '';
		foreach ($this->sections($info) as $section) {
			$body .= $this->renderHtmlTable($section['title'], $section['rows']);
		}

		$print_script = $auto_print ? '<script>window.onload = function () { window.print(); };</script>' : '';

		return '<!DOCTYPE html><html lang="'.(Lang::isPortuguese() ? 'pt-BR' : 'en').'"><head><meta charset="UTF-8">'
			.'<title>'.$this->esc($title).'</title>'
			.'<style>'
			.'body{font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1a1f36;margin:28px;background:#fff;}'
			.'h1{font-size:20px;margin:0 0 4px;}'
			.'.ghx-sub{color:#6b7a99;font-size:12px;margin-bottom:22px;}'
			.'h2{font-size:14px;margin:26px 0 8px;padding-bottom:4px;border-bottom:2px solid #dde3ec;}'
			.'table{width:100%;border-collapse:collapse;margin-bottom:4px;font-size:12px;}'
			.'th,td{border:1px solid #dde3ec;padding:6px 10px;text-align:left;vertical-align:top;word-break:break-word;}'
			.'thead th{background:#f4f6f9;font-weight:700;}'
			.'@media print{h2,table{break-inside:avoid;}}'
			.'</style></head><body>'
			.'<h1>'.$this->esc($title).'</h1>'
			.'<div class="ghx-sub">'.$this->esc(Lang::t('Generated at').' '.date('Y-m-d H:i:s')).'</div>'
			.$body
			.$print_script
			.'</body></html>';
	}

	private function renderHtmlTable(string $title, array $rows): string {
		$header = array_shift($rows);

		$html = '<h2>'.$this->esc($title).'</h2><table><thead><tr>';
		foreach ($header as $h) {
			$html .= '<th>'.$this->esc((string)$h).'</th>';
		}
		$html .= '</tr></thead><tbody>';

		if (!$rows) {
			$html .= '<tr><td colspan="'.count($header).'">'.$this->esc(Lang::t('No data')).'</td></tr>';
		}
		else {
			foreach ($rows as $row) {
				$html .= '<tr>';
				foreach ($row as $cell) {
					$html .= '<td>'.nl2br($this->esc((string)$cell)).'</td>';
				}
				$html .= '</tr>';
			}
		}

		return $html.'</tbody></table>';
	}

	private function esc($v): string {
		return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
	}

	// ------------------------------------------------------------------
	// XLSX (OOXML minimo, sem biblioteca externa)
	// ------------------------------------------------------------------

	public function toXlsx(array $info): string {
		$sheets = [];
		foreach ($this->sections($info) as $section) {
			$sheets[] = ['name' => $section['title'], 'rows' => $section['rows']];
		}

		return $this->buildXlsxZip($sheets);
	}

	private function buildXlsxZip(array $sheets): string {
		if (!class_exists('ZipArchive')) {
			throw new \RuntimeException(
				'PHP extension "zip" is not available on this server; XLSX export requires ext-zip.'
			);
		}

		$tmp_path = tempnam(sys_get_temp_dir(), 'ghi_xlsx_');
		if ($tmp_path === false) {
			throw new \RuntimeException('Could not create a temporary file for the XLSX export.');
		}

		$zip = new \ZipArchive();
		if ($zip->open($tmp_path, \ZipArchive::OVERWRITE) !== true) {
			@unlink($tmp_path);
			throw new \RuntimeException('Could not create the XLSX archive.');
		}

		$zip->addFromString('[Content_Types].xml', $this->xlsxContentTypes(count($sheets)));
		$zip->addFromString('_rels/.rels', $this->xlsxRootRels());
		$zip->addFromString('xl/workbook.xml', $this->xlsxWorkbook($sheets));
		$zip->addFromString('xl/_rels/workbook.xml.rels', $this->xlsxWorkbookRels(count($sheets)));

		$i = 1;
		foreach ($sheets as $sheet) {
			$zip->addFromString('xl/worksheets/sheet'.$i.'.xml', $this->xlsxSheet($sheet['rows']));
			$i++;
		}

		$zip->close();

		$bytes = file_get_contents($tmp_path);
		unlink($tmp_path);

		if ($bytes === false) {
			throw new \RuntimeException('Could not read the generated XLSX file.');
		}

		return $bytes;
	}

	private function xlsxContentTypes(int $sheet_count): string {
		$overrides = '';
		for ($i = 1; $i <= $sheet_count; $i++) {
			$overrides .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" '
				.'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			.'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			.'<Default Extension="xml" ContentType="application/xml"/>'
			.'<Override PartName="/xl/workbook.xml" '
			.'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			.$overrides
			.'</Types>';
	}

	private function xlsxRootRels(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			.'<Relationship Id="rId1" '
			.'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
			.'Target="xl/workbook.xml"/>'
			.'</Relationships>';
	}

	private function xlsxWorkbook(array $sheets): string {
		$xml_sheets = '';
		$i = 1;
		foreach ($sheets as $sheet) {
			// Nome da aba: limite de 31 chars do Excel; caracteres reservados
			// ( / \ ? * [ ] : ) nao ocorrem nos titulos das secoes.
			$name = $this->esc(mb_substr($sheet['name'], 0, 31));
			$xml_sheets .= '<sheet name="'.$name.'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
			$i++;
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
			.'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			.'<sheets>'.$xml_sheets.'</sheets>'
			.'</workbook>';
	}

	private function xlsxWorkbookRels(int $sheet_count): string {
		$rels = '';
		for ($i = 1; $i <= $sheet_count; $i++) {
			$rels .= '<Relationship Id="rId'.$i.'" '
				.'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
				.'Target="worksheets/sheet'.$i.'.xml"/>';
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			.$rels
			.'</Relationships>';
	}

	private function xlsxSheet(array $rows): string {
		$xml_rows = '';
		$r = 1;
		foreach ($rows as $row) {
			$cells = '';
			$c = 1;
			foreach ($row as $value) {
				$ref  = $this->xlsxColLetter($c).$r;
				$text = htmlspecialchars((string)$value, ENT_XML1, 'UTF-8');
				$cells .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
				$c++;
			}
			$xml_rows .= '<row r="'.$r.'">'.$cells.'</row>';
			$r++;
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			.'<sheetData>'.$xml_rows.'</sheetData>'
			.'</worksheet>';
	}

	private function xlsxColLetter(int $index): string {
		$letter = '';
		while ($index > 0) {
			$rem    = ($index - 1) % 26;
			$letter = chr(65 + $rem).$letter;
			$index  = intdiv($index - 1, 26);
		}

		return $letter;
	}
}
