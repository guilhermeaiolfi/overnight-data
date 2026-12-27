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
	/** The configured mapper could read the property but could not write its confirmed value. */
	case UnwritableProperty = 'unwritable_property';

	/** Propriedade do DTO foi editada após a captura de sincronização e preservada para o próximo flush(). */
	case LateLocalEdit = 'late_local_edit';

	/** Valor confirmado diverge do DTO, mas a propriedade já inicializada é readonly. */
	case ReadOnlyProperty = 'readonly_property';

	/** Relação singular confirmada vazia/irrepresentável, mas a propriedade tipada não aceita null. */
	case NonNullableProperty = 'non_nullable_property';

	/** Novo membro confirmado da relação não possui DTO compatível com a projeção (nunca vaza Record). */
	case UnrepresentableMember = 'unrepresentable_member';
}
