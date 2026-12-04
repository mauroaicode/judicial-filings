@php
    $rows = $rows ?? [];
    $summary = $summary ?? [
        'total' => 0,
        'red' => 0,
        'yellow' => 0,
        'green' => 0,
        'paused' => 0,
        'inactive' => 0,
        'none' => 0,
    ];
    $appliedFilters = $appliedFilters ?? [];
    $includePlaintiffs = (bool) ($includePlaintiffs ?? true);
    $includeDefendants = (bool) ($includeDefendants ?? true);
    $includeOtherSubjects = (bool) ($includeOtherSubjects ?? true);
    $subjectColumnsCount = ($includePlaintiffs ? 1 : 0) + ($includeDefendants ? 1 : 0) + ($includeOtherSubjects ? 1 : 0);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ __('process.processes_list_pdf_title') }} — {{ $organizationName }}</title>
    <style>
        @page { margin: 18px 20px 28px 20px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1F2937; line-height: 1.35; }
        .header-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .header-table td { vertical-align: middle; border: none; padding: 0; }
        .logo { height: 38px; width: auto; }
        .brand-block { text-align: right; }
        .brand-name { font-size: 14px; font-weight: bold; color: #24163E; margin: 0; }
        .brand-sub { font-size: 8.5px; color: #6B7280; margin: 2px 0 0 0; }
        .title { font-size: 16px; font-weight: bold; color: #24163E; margin: 0 0 2px 0; }
        .org-line { font-size: 11px; color: #374151; margin: 0 0 8px 0; }
        .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; background: #F3F0F9; }
        .meta-table td { padding: 7px 9px; border: 1px solid #E5E7EB; vertical-align: top; }
        .meta-label { display: block; font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; margin-bottom: 3px; }
        .meta-value { font-size: 10.5px; font-weight: bold; color: #24163E; }
        .filters-box { background: #F9FAFB; border: 1px solid #E5E7EB; padding: 6px 9px; margin-bottom: 10px; font-size: 8.5px; color: #374151; }
        .filters-title { font-weight: bold; color: #24163E; text-transform: uppercase; font-size: 8px; margin-right: 4px; }
        .filter-chip { display: inline-block; background: #EDE9FE; color: #24163E; border: 1px solid #DDD6FE; border-radius: 3px; padding: 1px 5px; margin: 1px 4px 1px 0; font-size: 8px; }
        .data-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .data-table thead { display: table-header-group; }
        .data-table tr { page-break-inside: avoid; }
        .data-table thead th { background: #24163E; color: #FFFFFF; font-size: 7.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.2px; padding: 6px 4px; border: 1px solid #1A1030; text-align: left; }
        .data-table tbody td { padding: 5px 4px; border: 1px solid #E5E7EB; vertical-align: top; font-size: 8.5px; word-wrap: break-word; overflow-wrap: break-word; }
        .data-table tbody tr:nth-child(odd) td { background: #FFFFFF; }
        .data-table tbody tr:nth-child(even) td { background: #F3F4F6; }
        .col-num { text-align: center; }
        .radicado { font-weight: bold; font-size: 8.2px; color: #111827; word-break: break-all; }
        .badge { display: inline-block; padding: 2px 5px; border-radius: 3px; font-size: 7.5px; font-weight: bold; text-transform: uppercase; }
        .badge-red { background: #FEE2E2; color: #B91C1C; }
        .badge-yellow { background: #FEF3C7; color: #B45309; }
        .badge-green { background: #DCFCE7; color: #15803D; }
        .badge-paused { background: #E0E7FF; color: #3730A3; }
        .badge-inactive { background: #E5E7EB; color: #374151; }
        .badge-none { background: #F3F4F6; color: #6B7280; }
        .summary-pills { margin-top: 2px; }
        .summary-pill { display: inline-block; padding: 1px 5px; border-radius: 3px; font-size: 8px; font-weight: bold; margin: 1px 3px 1px 0; }
        .empty { text-align: center; padding: 20px; color: #6B7280; border: 1px solid #E5E7EB; font-size: 9.5px; }
        .note-box { margin-top: 10px; background: #F9FAFB; border: 1px solid #E5E7EB; padding: 7px 9px; font-size: 8px; color: #4B5563; }
        .footer { position: fixed; left: 0; right: 0; bottom: -18px; font-size: 8px; color: #9CA3AF; text-align: center; border-top: 1px solid #E5E7EB; padding-top: 5px; }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td style="width: 55%;">
                @if($logoDataUri)
                    <img class="logo" src="{{ $logoDataUri }}" alt="NotiJudicial">
                @else
                    <p class="brand-name">NotiJudicial</p>
                @endif
            </td>
            <td class="brand-block" style="width: 45%;">
                <p class="brand-name">{{ config('app.name', 'NotiJudicial') }}</p>
                <p class="brand-sub">{{ __('process.processes_list_pdf_document_label') }}</p>
            </td>
        </tr>
    </table>

    <h1 class="title">{{ __('process.processes_list_pdf_title') }}</h1>
    <p class="org-line">{{ $organizationName }}</p>

    <table class="meta-table">
        <tr>
            <td style="width: 24%;">
                <span class="meta-label">{{ __('process.processes_list_pdf_organization') }}</span>
                <span class="meta-value">{{ $organizationName }}</span>
            </td>
            <td style="width: 18%;">
                <span class="meta-label">{{ __('process.processes_list_pdf_generated_at') }}</span>
                <span class="meta-value">{{ $generatedAt }}</span>
            </td>
            <td style="width: 14%;">
                <span class="meta-label">{{ __('process.processes_list_pdf_total') }}</span>
                <span class="meta-value">{{ number_format((int) $summary['total']) }}</span>
            </td>
            <td style="width: 44%;">
                <span class="meta-label">{{ __('process.processes_list_pdf_semaphore_summary') }}</span>
                <div class="summary-pills">
                    <span class="summary-pill badge-red">{{ __('process.processes_list_pdf_semaphore_red') }}: {{ (int) $summary['red'] }}</span>
                    <span class="summary-pill badge-yellow">{{ __('process.processes_list_pdf_semaphore_yellow') }}: {{ (int) $summary['yellow'] }}</span>
                    <span class="summary-pill badge-green">{{ __('process.processes_list_pdf_semaphore_green') }}: {{ (int) $summary['green'] }}</span>
                    @if((int) $summary['paused'] > 0)
                        <span class="summary-pill badge-paused">{{ __('process.processes_list_pdf_semaphore_paused') }}: {{ (int) $summary['paused'] }}</span>
                    @endif
                    @if((int) $summary['inactive'] > 0)
                        <span class="summary-pill badge-inactive">{{ __('process.processes_list_pdf_semaphore_inactive') }}: {{ (int) $summary['inactive'] }}</span>
                    @endif
                    @if((int) $summary['none'] > 0)
                        <span class="summary-pill badge-none">{{ __('process.processes_list_pdf_semaphore_none') }}: {{ (int) $summary['none'] }}</span>
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <div class="filters-box">
        <span class="filters-title">{{ __('process.processes_list_pdf_filters_label') }}:</span>
        @if(count($appliedFilters) === 0)
            <span>{{ __('process.processes_list_pdf_no_filters') }}</span>
        @else
            @foreach($appliedFilters as $filter)
                <span class="filter-chip"><strong>{{ $filter['label'] }}:</strong> {{ $filter['value'] }}</span>
            @endforeach
        @endif
    </div>

    @if(count($rows) === 0)
        <div class="empty">{{ __('process.processes_list_pdf_empty') }}</div>
    @else
        @php
            // Allocate column widths dynamically so total is always 100%.
            $subjectWidth = match ($subjectColumnsCount) {
                3 => 9,
                2 => 12,
                1 => 14,
                default => 0,
            };
            $courtWidth = match ($subjectColumnsCount) {
                3 => 15,
                2 => 16,
                1 => 22,
                default => 28,
            };
            $classWidth = match ($subjectColumnsCount) {
                3 => 9,
                2 => 10,
                1 => 12,
                default => 16,
            };
            $radicadoWidth = match ($subjectColumnsCount) {
                3, 2 => 14,
                1 => 15,
                default => 17,
            };
            $roleWidth = match ($subjectColumnsCount) {
                3, 2 => 7,
                1 => 8,
                default => 9,
            };
            $semaphoreWidth = $subjectColumnsCount === 3 ? 9 : 10;
            $statusWidth = match ($subjectColumnsCount) {
                3 => 8,
                2, 1 => 9,
                default => 10,
            };
            $lastActionWidth = $subjectColumnsCount === 3 ? 8 : 7;
            $numWidth = 3;
        @endphp
        <table class="data-table">
            <thead>
                <tr>
                    <th class="col-num" style="width: {{ $numWidth }}%;">#</th>
                    <th style="width: {{ $radicadoWidth }}%;">{{ __('process.processes_list_pdf_col_radicado') }}</th>
                    <th style="width: {{ $courtWidth }}%;">{{ __('process.processes_list_pdf_col_court') }}</th>
                    <th style="width: {{ $classWidth }}%;">{{ __('process.processes_list_pdf_col_class') }}</th>
                    <th style="width: {{ $roleWidth }}%;">{{ __('process.processes_list_pdf_col_role') }}</th>
                    <th style="width: {{ $semaphoreWidth }}%;">{{ __('process.processes_list_pdf_col_semaphore') }}</th>
                    <th style="width: {{ $statusWidth }}%;">{{ __('process.processes_list_pdf_col_status') }}</th>
                    <th style="width: {{ $lastActionWidth }}%;">{{ __('process.processes_list_pdf_col_last_action') }}</th>
                    @if($includePlaintiffs)
                        <th style="width: {{ $subjectWidth }}%;">{{ __('process.processes_list_pdf_col_plaintiff') }}</th>
                    @endif
                    @if($includeDefendants)
                        <th style="width: {{ $subjectWidth }}%;">{{ __('process.processes_list_pdf_col_defendant') }}</th>
                    @endif
                    @if($includeOtherSubjects)
                        <th style="width: {{ $subjectWidth }}%;">{{ __('process.processes_list_pdf_col_other_subjects') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $index => $row)
                    @php
                        $semaphoreKey = (string) ($row['semaphore_key'] ?? 'none');
                        $badgeClass = match ($semaphoreKey) {
                            'red' => 'badge-red',
                            'yellow' => 'badge-yellow',
                            'green' => 'badge-green',
                            'paused' => 'badge-paused',
                            'inactive' => 'badge-inactive',
                            default => 'badge-none',
                        };
                    @endphp
                    <tr>
                        <td class="col-num">{{ $index + 1 }}</td>
                        <td class="radicado">{{ $row['process_number_formatted'] ?? $row['process_number'] }}</td>
                        <td>{{ $row['court'] ?: '—' }}</td>
                        <td>{{ $row['process_class'] ?: '—' }}</td>
                        <td>{{ $row['lawyer_role'] ?: '—' }}</td>
                        <td><span class="badge {{ $badgeClass }}">{{ $row['semaphore_label'] ?? '—' }}</span></td>
                        <td>{{ $row['status_label'] ?? '—' }}</td>
                        <td>{{ $row['last_activity_date'] ?: '—' }}</td>
                        @if($includePlaintiffs)
                            <td>{{ $row['plaintiff'] ?: '—' }}</td>
                        @endif
                        @if($includeDefendants)
                            <td>{{ $row['defendant'] ?: '—' }}</td>
                        @endif
                        @if($includeOtherSubjects)
                            <td>{{ $row['other_subjects'] ?: '—' }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="note-box">
        {{ __('process.processes_list_pdf_note') }}
    </div>

    <div class="footer">
        {{ __('process.processes_list_pdf_footer', ['app' => config('app.name', 'NotiJudicial'), 'generated' => $generatedAt]) }}
    </div>
</body>
</html>
