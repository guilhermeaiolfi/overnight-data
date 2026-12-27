<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\Record\Record;

/**
 * Motivo explícito pelo qual um caminho de um DTO não pôde ser reconciliado integralmente
 * após um COMMIT confirmado.
 */
enum ReconciliationIssueKind: string
{
	/** Propriedade do DTO foi editada após a captura de sincronização e preservada para o próximo flush(). */
	case LateLocalEdit = 'late_local_edit';

	/** Novo membro confirmado da relação não possui DTO compatível com a projeção (nunca vaza Record). */
	case UnrepresentableMember = 'unrepresentable_member';
}
