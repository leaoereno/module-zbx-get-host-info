<?php declare(strict_types = 1);

namespace Modules\GetHostInfo\Actions;

use CController as CAction;
use CControllerResponseData;
use CControllerResponseFatal;
use Modules\GetHostInfo\HostInfoCollector;
use Modules\GetHostInfo\Lang;

/**
 * Controller: gethostinfo.view
 *
 * Delega toda a coleta via API para HostInfoCollector (compartilhada com o
 * controller de exportacao, gethostinfo.export) e entrega um array $data ja
 * normalizado para a view. Nenhuma chamada de API ou logica de negocio deve
 * viver na view.
 */
class GetHostInfoView extends CAction {

	public function init(): void {
		// Acao somente leitura, sem alteracao de dados -> CSRF nao se aplica.
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'host' => 'string'
		];

		$ret = $this->validateInput($fields);

		if (!$ret) {
			$this->setResponse(new CControllerResponseFatal());
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		// Mesmo perfil do modulo original: qualquer usuario logado.
		// A API roda no contexto do usuario, entao ele so enxerga hosts dos
		// grupos que tem permissao de leitura.
		$permit_user_types = [USER_TYPE_ZABBIX_USER, USER_TYPE_ZABBIX_ADMIN, USER_TYPE_SUPER_ADMIN];

		return in_array($this->getUserType(), $permit_user_types, true);
	}

	protected function doAction(): void {
		$search    = trim((string)$this->getInput('host', ''));
		$collector = new HostInfoCollector();

		$data = [
			'search'         => $search,
			'hosts_datalist' => [],
			'state'          => 'empty',   // empty | multiple | none | found | error
			'info'           => null,
			'error'          => null
		];

		// A lista de autocomplete e cosmetica: se falhar, a busca continua
		// funcionando normalmente, so perde a sugestao de nomes.
		try {
			$data['hosts_datalist'] = $collector->getHostsDatalist();
		}
		catch (\Throwable $e) {
			$data['hosts_datalist'] = [];
		}

		if ($search === '') {
			$this->respond($data);
			return;
		}

		try {
			// Resolve o host pelo nome tecnico OU display name.
			$resolved = $collector->resolveHostId($search);
		}
		catch (\Throwable $e) {
			$data['state'] = 'error';
			$data['error'] = $e->getMessage();
			$this->respond($data);
			return;
		}

		if ($resolved['state'] === 'none') {
			$data['state'] = 'none';
			$this->respond($data);
			return;
		}

		if ($resolved['state'] === 'multiple') {
			$data['state']       = 'multiple';
			$data['match_count'] = $resolved['match_count'];
			$this->respond($data);
			return;
		}

		try {
			$data['state'] = 'found';
			$data['info']  = $collector->collectHostInfo($resolved['hostid']);
		}
		catch (\Throwable $e) {
			// Host pode ter sido removido entre o resolveHostId() acima e a
			// coleta, ou uma sub-chamada de API falhou (permissao, timeout,
			// etc.). Mostra um card de erro em vez de derrubar a pagina inteira.
			$data['state'] = 'error';
			$data['error'] = $e->getMessage();
			$data['info']  = null;
		}

		$this->respond($data);
	}

	private function respond(array $data): void {
		$data['title'] = Lang::t('Host info (read-only)');
		$this->setResponse(new CControllerResponseData($data));
	}
}
