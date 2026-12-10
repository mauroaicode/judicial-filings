<?php

declare(strict_types=1);

use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Sleep;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Src\Application\Shared\EkoguiAudit\Jobs\ConsultEkoguiRadicadoJob;
use Src\Application\Shared\EkoguiAudit\Services\EkoguiExcelReaderService;
use Src\Application\Shared\Exceptions\ApiEmptyProcessesException;
use Src\Application\Shared\Exceptions\ApiProxyFailureException;
use Src\Application\Shared\Services\JudicialBranchConsultService;

beforeEach(function (): void {
    Sleep::fake();
    config(['judicial-sync.jobs.sync_process.tries' => 3]);
    $this->tempDir = sys_get_temp_dir().'/ekogui_audit_test_'.uniqid();
    mkdir($this->tempDir, 0775, true);
});

afterEach(function (): void {
    if (isset($this->tempDir) && is_dir($this->tempDir)) {
        foreach (glob($this->tempDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }
});

function createSampleEkoguiWorkbook(string $path): void
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('ACTIVOS');

    $headers = [
        'A' => 'Contador procesos',
        'B' => 'Número Ekogui',
        'C' => "Código único del\nproceso",
        'F' => 'Jurisdicción',
        'G' => 'Acción O Medio de Control',
        'H' => 'Despacho Judicial Inicial',
        'I' => 'Entidad',
        'K' => 'Calidad',
        'L' => 'Despacho Judicial Actual',
        'M' => 'Fecha de registro del proceso',
        'P' => 'Identificación contraparte',
        'Q' => 'Nombre contraparte',
        'R' => 'Contraparte entidad',
        'S' => 'Contraparte persona natural',
        'T' => 'Contraparte persona jurídica',
    ];
    foreach ($headers as $col => $title) {
        $sheet->setCellValue("{$col}1", $title);
    }

    $rows = [
        // Row 2: Disponible + coincide
        [
            'A' => 1, 'B' => '712206', 'C' => '76001310500820150013100',
            'F' => 'ORDINARIO LABORAL', 'G' => 'ORDINARIO LABORAL',
            'H' => 'JUZGADO 08 LABORAL DEL CIRCUITO DE CALI',
            'I' => 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.', 'K' => 'DEMANDADO',
            'L' => 'JUZGADO 08 LABORAL DEL CIRCUITO DE CALI', 'M' => '2015/09/08',
            'P' => '38559384', 'Q' => 'NORELLA GALVIS MENDEZ',
            'S' => '38559384/NORELLA GALVIS MENDEZ',
        ],
        // Row 3: Privado
        [
            'A' => 1, 'B' => '712207', 'C' => '76001310500820150013200',
            'F' => 'ORDINARIO LABORAL', 'G' => 'ORDINARIO LABORAL',
            'I' => 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.', 'K' => 'DEMANDADO',
            'Q' => 'CARLOS PRIVADO',
        ],
        // Row 4: No encontrado
        [
            'A' => 1, 'B' => '712208', 'C' => '76001310500820150013300',
            'F' => 'ORDINARIO LABORAL', 'G' => 'ORDINARIO LABORAL',
            'I' => 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.', 'K' => 'DEMANDADO',
            'Q' => 'MARIA AUSENTE',
        ],
        // Row 5: Fallo técnico (proxy)
        [
            'A' => 1, 'B' => '712209', 'C' => '76001310500820150013400',
            'F' => 'ORDINARIO LABORAL', 'G' => 'ORDINARIO LABORAL',
            'I' => 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.', 'K' => 'DEMANDADO',
            'Q' => 'JUAN ERROR',
        ],
        // Row 6: Radicado inválido
        [
            'A' => 1, 'B' => '712210', 'C' => '12345',
            'F' => 'ORDINARIO LABORAL', 'G' => 'ORDINARIO LABORAL',
            'I' => 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.', 'K' => 'DEMANDADO',
            'Q' => 'PEDRO INVALIDO',
        ],
    ];

    foreach ($rows as $idx => $data) {
        $rowNum = $idx + 2;
        foreach ($data as $col => $val) {
            $sheet->setCellValue("{$col}{$rowNum}", $val);
        }
    }

    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();
}

it('consults radicados synchronously and generates result Excel alongside input with final report sheet', function (): void {
    $inputPath = $this->tempDir.'/INFORME_TEST.xlsx';
    $expectedOutputPath = $this->tempDir.'/INFORME_TEST - RESULTADO RAMA.xlsx';
    createSampleEkoguiWorkbook($inputPath);

    $consultMock = Mockery::mock(JudicialBranchConsultService::class);
    $consultMock->shouldReceive('withSeed')->andReturnSelf();

    // Radicado 1: Disponible con detalle y sujetos coincidentes
    $consultMock->shouldReceive('fetchProcesses')
        ->with('76001310500820150013100')
        ->once()
        ->andReturn((object) [
            'isSuccessful' => true,
            'data' => [[
                'idProceso' => 9001001,
                'llaveProceso' => '76001310500820150013100',
                'fechaProceso' => '2015-09-08T00:00:00',
                'fechaUltimaActuacion' => '2026-11-20T00:00:00',
                'despacho' => 'JUZGADO 008 LABORAL DEL CIRCUITO DE CALI',
                'departamento' => 'VALLE DEL CAUCA',
                'sujetosProcesales' => 'Demandante: NORELLA GALVIS MENDEZ | Demandado: EMCALI EICE ESP',
                'esPrivado' => false,
            ]],
        ]);
    $consultMock->shouldReceive('fetchDetailProcess')
        ->with(9001001)
        ->once()
        ->andReturn((object) [
            'isSuccessful' => true,
            'data' => [
                'idProceso' => 9001001,
                'llaveProceso' => '76001310500820150013100',
                'fechaProceso' => '2015-09-08T00:00:00',
                'despacho' => 'JUZGADO 008 LABORAL DEL CIRCUITO DE CALI',
                'ponente' => 'JUEZ OCTAVO LABORAL',
                'tipoProceso' => 'Ordinario',
                'claseProceso' => 'Laboral',
                'subclaseProceso' => 'Primera Instancia',
                'recurso' => 'Sin Tipo de Recurso',
                'ubicacion' => 'Despacho',
                'contenidoRadicacion' => 'DEMANDA ORDINARIA LABORAL',
                'esPrivado' => false,
            ],
        ]);
    $consultMock->shouldReceive('fetchSubjectsByProcess')
        ->with(9001001)
        ->once()
        ->andReturn((object) [
            'isSuccessful' => true,
            'data' => [
                [
                    'idRegSujeto' => 1,
                    'tipoSujeto' => 'Demandante/accionante',
                    'esEmplazado' => false,
                    'identificacion' => '38559384',
                    'nombreRazonSocial' => 'NORELLA GALVIS MENDEZ',
                ],
                [
                    'idRegSujeto' => 2,
                    'tipoSujeto' => 'Demandado/indiciado/causante',
                    'esEmplazado' => false,
                    'identificacion' => '890399003',
                    'nombreRazonSocial' => 'EMPRESAS MUNICIPALES DE CALI EMCALI EICE ESP',
                ],
            ],
        ]);

    // Radicado 2: Privado
    $consultMock->shouldReceive('fetchProcesses')
        ->with('76001310500820150013200')
        ->once()
        ->andReturn((object) [
            'isSuccessful' => true,
            'data' => [[
                'idProceso' => 9001002,
                'llaveProceso' => '76001310500820150013200',
                'despacho' => 'JUZGADO 008 LABORAL DEL CIRCUITO DE CALI',
                'esPrivado' => true,
            ]],
        ]);

    // Radicado 3: No encontrado
    $consultMock->shouldReceive('fetchProcesses')
        ->with('76001310500820150013300')
        ->once()
        ->andThrow(new ApiEmptyProcessesException('Sin resultados'));

    // Radicado 4: Fallo proxy persistente (3 intentos)
    $consultMock->shouldReceive('fetchProcesses')
        ->with('76001310500820150013400')
        ->times(3)
        ->andThrow(new ApiProxyFailureException('Proxy curl error: cURL error 28'));

    app()->instance(JudicialBranchConsultService::class, $consultMock);

    $this->artisan('judicial:audit-ekogui-excel', [
        'file' => $inputPath,
        '--sync' => true,
    ])->assertSuccessful();

    expect(is_file($expectedOutputPath))->toBeTrue();

    $outputSpreadsheet = IOFactory::load($expectedOutputPath);
    expect($outputSpreadsheet->getSheetNames())->toBe([
        'Resultados Rama',
        'Sujetos Procesales',
        'Informe Consulta',
    ]);

    // Verificar pestaña 1: Resultados Rama
    $resultsSheet = $outputSpreadsheet->getSheetByName('Resultados Rama');
    expect($resultsSheet->getCell('C2')->getValue())->toBe('76001310500820150013100')
        ->and($resultsSheet->getCell('E2')->getValue())->toBe('DISPONIBLE')
        ->and($resultsSheet->getCell('L2')->getValue())->toBe('JUEZ OCTAVO LABORAL')
        ->and($resultsSheet->getCell('M2')->getValue())->toBe('Ordinario')
        ->and($resultsSheet->getCell('AC2')->getValue())->toBe('COINCIDE')
        ->and($resultsSheet->getCell('E3')->getValue())->toBe('PRIVADO')
        ->and($resultsSheet->getCell('E4')->getValue())->toBe('NO ENCONTRADO')
        ->and($resultsSheet->getCell('E5')->getValue())->toBe('ERROR CONSULTA')
        ->and($resultsSheet->getCell('E6')->getValue())->toBe('RADICADO INVALIDO');

    // Verificar pestaña 2: Sujetos Procesales
    $subjectsSheet = $outputSpreadsheet->getSheetByName('Sujetos Procesales');
    expect($subjectsSheet->getHighestDataRow())->toBe(3)
        ->and($subjectsSheet->getCell('F2')->getValue())->toBe('NORELLA GALVIS MENDEZ');

    // Verificar pestaña 3 (al final): Informe Consulta
    $reportSheet = $outputSpreadsheet->getSheetByName('Informe Consulta');
    $reportValues = $reportSheet->toArray();
    $flatReport = json_encode($reportValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect($flatReport)->toContain('Disponibles (públicos) en Rama Judicial')
        ->and($flatReport)->toContain('Privados en Rama Judicial')
        ->and($flatReport)->toContain('No encontrados en Rama Judicial')
        ->and($flatReport)->toContain('Fallidos por error técnico / red / WAF')
        ->and($flatReport)->toContain('76001310500820150013400');

    $outputSpreadsheet->disconnectWorksheets();
});

it('dispatches a Horizon batch on judicial-sync queue in default async mode', function (): void {
    Bus::fake();

    $inputPath = $this->tempDir.'/INFORME_BATCH.xlsx';
    createSampleEkoguiWorkbook($inputPath);

    $this->artisan('judicial:audit-ekogui-excel', [
        'file' => $inputPath,
    ])->assertSuccessful();

    Bus::assertBatched(function (PendingBatch $batch): bool {
        return $batch->queue() === 'judicial-sync'
            && $batch->allowsFailures()
            && $batch->jobs->count() === 4
            && $batch->jobs->every(fn ($job): bool => $job instanceof ConsultEkoguiRadicadoJob);
    });
});

it('reads the real EKOGUI Excel file accurately', function (): void {
    $realPath = base_path('documents/INFORME EKOGUI - NOVIEMBRE 2026.xlsx');
    if (! is_file($realPath)) {
        $this->markTestSkipped('Real EKOGUI file not present.');
    }

    $reader = new EkoguiExcelReaderService;
    $rows = $reader->read($realPath, 'ACTIVOS', 10);

    expect($rows)->toHaveCount(10)
        ->and($rows[0]->radicado)->toBe('25000232600020070051601')
        ->and($rows[0]->isValidRadicado)->toBeTrue()
        ->and($rows[0]->entity)->toBe('EMPRESAS MUNICIPALES DE CALI EICE E.S.P.')
        ->and($rows[0]->expectedPlaintiffs)->not->toBeEmpty()
        ->and($rows[0]->expectedDefendants)->not->toBeEmpty();
});
