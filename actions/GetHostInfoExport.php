<?php declare(strict_types = 1);

namespace Modules\GetHostInfo\Actions;

use CController as CAction;
use CControllerResponseFatal;
use Modules\GetHostInfo\HostInfoCollector;
use Modules\GetHostInfo\HostInfoExporter;
use Modules\GetHostInfo\Lang;

/**
 * Controller: gethostinfo.export
 *
 * Acao sem layout (ver manifest.json): produz um arquivo (CSV, XLSX, HTML
 * autonomo ou uma pagina de impressao para "Salvar como PDF") e termina a
 * requisicao via exit, sem passar pelo pipeline normal de view/layout do
 * Zabbix. Reaproveita o mesmo HostInfoCollector da tela gethostinfo.view,
 * entao o conteudo exportado e sempre consistente com o que a tela mostra.
 */
class GetHostInfoExport extends CAction {

	private const TYPES = ['csv', 'xlsx', 'html', 'print'];

	public function init(): void {
		// Acao somente leitura, sem alteracao de dados -> CSRF nao se aplica.
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'host' => 'string',
			'type' => 'string'
		];

		// 'type' precisa ser um dos formatos suportados; validateInput() so
		// checa o tipo do campo, nao a obrigatoriedade/valor, entao o
		// in_array() cobre isso aqui.
		$ret = $this->validateInput($fields)
			&& in_array($this->getInput('type', ''), self::TYPES, true);

		if (!$ret) {
			$this->setResponse(new CControllerResponseFatal());
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		// Mesmo perfil da tela: qualquer usuario logado. A API roda no
		// contexto do usuario, entao ele so exporta hosts dos grupos que tem
		// permissao de leitura.
		$permit_user_types = [USER_TYPE_ZABBIX_USER, USER_TYPE_ZABBIX_ADMIN, USER_TYPE_SUPER_ADMIN];

		return in_array($this->getUserType(), $permit_user_types, true);
	}

	protected function doAction(): void {
		$search = trim((string)$this->getInput('host', ''));
		$type   = $this->getInput('type');

		$collector = new HostInfoCollector();
		$info      = null;
		$error     = null;

		if ($search === '') {
			$error = Lang::t('Type the host\'s technical or display name above and click "Search host".');
		}
		else {
			try {
				$resolved = $collector->resolveHostId($search);

				if ($resolved['state'] === 'found') {
					$info = $collector->collectHostInfo($resolved['hostid']);
				}
				elseif ($resolved['state'] === 'multiple') {
					$error = Lang::t('The pattern "%1$s" returned %2$d hosts. Refine your search and try again.',
						$search, (int)$resolved['match_count']);
				}
				else {
					$error = Lang::t('The pattern "%s" returned no hosts. Check your search and try again.', $search);
				}
			}
			catch (\Throwable $e) {
				$error = $e->getMessage();
			}
		}

		if ($info === null) {
			$this->sendPlainError($error ?? Lang::t('Unknown error. Try again shortly.'));
			return;
		}

		$exporter = new HostInfoExporter();

		try {
			switch ($type) {
				case 'csv':
					$this->send('text/csv; charset=UTF-8', $this->filename($info, 'csv'),
						$exporter->toCsv($info), true);
					break;

				case 'xlsx':
					$this->send('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
						$this->filename($info, 'xlsx'), $exporter->toXlsx($info), true);
					break;

				case 'html':
					$this->send('text/html; charset=UTF-8', $this->filename($info, 'html'),
						$exporter->toStandaloneHtml($info), true);
					break;

				case 'print':
					// Sem download: abre inline numa nova aba e dispara o
					// dialogo de impressao do navegador (ver HostInfoExporter).
					$this->send('text/html; charset=UTF-8', $this->filename($info, 'html'),
						$exporter->toPrintableHtml($info), false);
					break;
			}
		}
		catch (\Throwable $e) {
			// Ex.: ext-zip indisponivel no servidor para o XLSX.
			$this->sendPlainError($e->getMessage());
		}
	}

	private function filename(array $info, string $ext): string {
		$host = preg_replace('/[^A-Za-z0-9_-]+/', '_', $info['host']);

		return 'host-info_'.$host.'_'.date('Ymd-His').'.'.$ext;
	}

	private function send(string $content_type, string $filename, string $body, bool $attachment): void {
		header('Content-Type: '.$content_type);
		header('Content-Disposition: '.($attachment ? 'attachment' : 'inline').'; filename="'.$filename.'"');
		header('Content-Length: '.strlen($body));
		echo $body;
		exit;
	}

	private function sendPlainError(string $message): void {
		header('Content-Type: text/plain; charset=UTF-8');
		http_response_code(422);
		echo $message;
		exit;
	}
}
