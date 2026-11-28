<?php

declare(strict_types=1);

namespace Src\Application\Shared\Exceptions;

use Exception;
use Src\Domain\Process\Enums\ManualRegistrationRequestReason;
use Src\Domain\Process\Enums\ProcessLawyerRole;

/**
 * El radicado no puede darse de alta por consulta automática (privado / no encontrado).
 * HTTP sincrónico: responder 202 para que el abogado complete el modal (aún no hay solicitud).
 * Job de cola: notificar al abogado para completar datos; no crear la solicitud vacía.
 */
class ManualRegistrationRequiredException extends Exception
{
    public function __construct(
        public readonly string $processNumber,
        public readonly ManualRegistrationRequestReason $reason,
        public readonly ?ProcessLawyerRole $lawyerRole = null,
    ) {
        parent::__construct($reason->label());
    }
}
