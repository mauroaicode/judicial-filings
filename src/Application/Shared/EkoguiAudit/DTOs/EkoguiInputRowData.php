<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\DTOs;

final readonly class EkoguiInputRowData
{
    /**
     * @param  list<array{name: string, identification: string|null}>  $expectedPlaintiffs
     * @param  list<array{name: string, identification: string|null}>  $expectedDefendants
     */
    public function __construct(
        public int $rowNumber,
        public ?string $ekoguiNumber,
        public string $radicadoRaw,
        public string $radicado,
        public bool $isValidRadicado,
        public ?string $jurisdiction,
        public ?string $actionType,
        public ?string $initialCourt,
        public ?string $entity,
        public ?string $entityRole,
        public ?string $currentCourt,
        public ?string $registrationDate,
        public ?string $counterpartyId,
        public ?string $counterpartyName,
        public ?string $counterpartyEntity,
        public ?string $counterpartyNaturalPerson,
        public ?string $counterpartyLegalPerson,
        public array $expectedPlaintiffs,
        public array $expectedDefendants,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'row_number' => $this->rowNumber,
            'ekogui_number' => $this->ekoguiNumber,
            'radicado_raw' => $this->radicadoRaw,
            'radicado' => $this->radicado,
            'is_valid_radicado' => $this->isValidRadicado,
            'jurisdiction' => $this->jurisdiction,
            'action_type' => $this->actionType,
            'initial_court' => $this->initialCourt,
            'entity' => $this->entity,
            'entity_role' => $this->entityRole,
            'current_court' => $this->currentCourt,
            'registration_date' => $this->registrationDate,
            'counterparty_id' => $this->counterpartyId,
            'counterparty_name' => $this->counterpartyName,
            'counterparty_entity' => $this->counterpartyEntity,
            'counterparty_natural_person' => $this->counterpartyNaturalPerson,
            'counterparty_legal_person' => $this->counterpartyLegalPerson,
            'expected_plaintiffs' => $this->expectedPlaintiffs,
            'expected_defendants' => $this->expectedDefendants,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            rowNumber: (int) ($data['row_number'] ?? 0),
            ekoguiNumber: isset($data['ekogui_number']) ? (string) $data['ekogui_number'] : null,
            radicadoRaw: (string) ($data['radicado_raw'] ?? ''),
            radicado: (string) ($data['radicado'] ?? ''),
            isValidRadicado: (bool) ($data['is_valid_radicado'] ?? false),
            jurisdiction: isset($data['jurisdiction']) ? (string) $data['jurisdiction'] : null,
            actionType: isset($data['action_type']) ? (string) $data['action_type'] : null,
            initialCourt: isset($data['initial_court']) ? (string) $data['initial_court'] : null,
            entity: isset($data['entity']) ? (string) $data['entity'] : null,
            entityRole: isset($data['entity_role']) ? (string) $data['entity_role'] : null,
            currentCourt: isset($data['current_court']) ? (string) $data['current_court'] : null,
            registrationDate: isset($data['registration_date']) ? (string) $data['registration_date'] : null,
            counterpartyId: isset($data['counterparty_id']) ? (string) $data['counterparty_id'] : null,
            counterpartyName: isset($data['counterparty_name']) ? (string) $data['counterparty_name'] : null,
            counterpartyEntity: isset($data['counterparty_entity']) ? (string) $data['counterparty_entity'] : null,
            counterpartyNaturalPerson: isset($data['counterparty_natural_person']) ? (string) $data['counterparty_natural_person'] : null,
            counterpartyLegalPerson: isset($data['counterparty_legal_person']) ? (string) $data['counterparty_legal_person'] : null,
            expectedPlaintiffs: is_array($data['expected_plaintiffs'] ?? null) ? $data['expected_plaintiffs'] : [],
            expectedDefendants: is_array($data['expected_defendants'] ?? null) ? $data['expected_defendants'] : [],
        );
    }
}
