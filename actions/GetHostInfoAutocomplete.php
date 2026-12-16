<?php declare(strict_types = 1);

namespace Modules\GetHostInfo\Actions;

use CController as CAction;
use CControllerResponseData;
use CControllerResponseFatal;
use Modules\GetHostInfo\HostInfoCollector;

/**
 * Controller: gethostinfo.autocomplete
 *
 * Endpoint JSON (layout.json) para o autocomplete de host da view
 * gethostinfo.view: busca sob demanda na API a cada termo digitado, em vez
 * de pre-carregar uma lista capada no HTML (ver HostInfoCollector::searchHosts()
 * para o motivo da mudanca de arquitetura).
 */
class GetHostInfoAutocomplete extends CAction {

	private const MIN_CHARS = 3;

	public function init(): void {
		// Acao somente leitura, sem alteracao de dados -> CSRF nao se aplica.
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'term' => 'string'
		];

		$ret = $this->validateInput($fields);

		if (!$ret) {
			$this->setResponse(new CControllerResponseFatal());
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		// Mesmo perfil da tela principal: qualquer usuario logado. A API roda
		// no contexto do usuario, entao ele so enxerga hosts dos grupos que
		// tem permissao de leitura.
		$permit_user_types = [USER_TYPE_ZABBIX_USER, USER_TYPE_ZABBIX_ADMIN, USER_TYPE_SUPER_ADMIN];

		return in_array($this->getUserType(), $permit_user_types, true);
	}

	protected function doAction(): void {
		$term = trim((string)$this->getInput('term', ''));

		$matches = [];
		if (mb_strlen($term) >= self::MIN_CHARS) {
			try {
				$matches = (new HostInfoCollector())->searchHosts($term);
			}
			catch (\Throwable $e) {
				// Autocomplete e cosmetico: se a busca falhar, devolve lista
				// vazia em vez de derrubar a sugestao com erro 500.
				$matches = [];
			}
		}

		$this->setResponse(new CControllerResponseData(['matches' => $matches]));
	}
}
