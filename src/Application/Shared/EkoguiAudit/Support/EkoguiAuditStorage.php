<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\Support;

use RuntimeException;

class EkoguiAuditStorage
{
    public function runDirectory(string $runId): string
    {
        return storage_path('app/ekogui-audits/'.$runId);
    }

    public function resultsDirectory(string $runId): string
    {
        return $this->runDirectory($runId).'/results';
    }

    public function manifestPath(string $runId): string
    {
        return $this->runDirectory($runId).'/manifest.json';
    }

    public function resultPath(string $runId, string $radicado): string
    {
        $safeRadicado = preg_replace('/[^a-zA-Z0-9_-]/', '_', $radicado) ?: 'unknown';

        return $this->resultsDirectory($runId).'/'.$safeRadicado.'.json';
    }

    public function ensureRunDirectories(string $runId): void
    {
        $resultsDir = $this->resultsDirectory($runId);

        if (! is_dir($resultsDir) && ! mkdir($resultsDir, 0775, true) && ! is_dir($resultsDir)) {
            throw new RuntimeException("No se pudo crear el directorio de auditoría: {$resultsDir}");
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function writeManifest(string $runId, array $manifest): void
    {
        $this->ensureRunDirectories($runId);
        $this->writeJsonAtomically($this->manifestPath($runId), $manifest);
    }

    /**
     * @return array<string, mixed>
     */
    public function readManifest(string $runId): array
    {
        $path = $this->manifestPath($runId);

        if (! is_file($path)) {
            throw new RuntimeException("No existe el manifiesto de corrida para run_id={$runId} en {$path}");
        }

        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded)) {
            throw new RuntimeException("El manifiesto de corrida en {$path} no contiene JSON válido.");
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function writeResult(string $runId, string $radicado, array $result): void
    {
        $this->ensureRunDirectories($runId);
        $this->writeJsonAtomically($this->resultPath($runId, $radicado), $result);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readResult(string $runId, string $radicado): ?array
    {
        $path = $this->resultPath($runId, $radicado);

        if (! is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeJsonAtomically(string $path, array $payload): void
    {
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! is_string($encoded)) {
            throw new RuntimeException("No se pudo serializar JSON para {$path}");
        }

        $tmpPath = $path.'.tmp_'.bin2hex(random_bytes(8));
        if (file_put_contents($tmpPath, $encoded, LOCK_EX) === false) {
            throw new RuntimeException("No se pudo escribir el archivo temporal {$tmpPath}");
        }

        if (! rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new RuntimeException("No se pudo mover {$tmpPath} a {$path}");
        }
    }
}
