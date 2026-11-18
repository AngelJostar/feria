<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class CircleCipher
{
    public function encrypt(#[\SensitiveParameter] string $secret, string $publicKey): string
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{64}$/D', $secret) && strlen($publicKey) < 12000, 502, 'La autorización de Circle no tiene el formato esperado.');
        $process = new Process([config('feria.node_binary', 'node'), resource_path('js/circle-cipher.cjs')], base_path(), null, json_encode(['secret' => $secret, 'publicKey' => $publicKey], JSON_THROW_ON_ERROR), 10);
        try {
            $process->run();
        } catch (\Throwable) {
            abort(503, 'No se pudo preparar el cifrado de Circle. Revisa que Node.js esté disponible en el servidor.');
        }
        abort_unless($process->isSuccessful(), 503, 'No se pudo preparar el cifrado de Circle. Revisa la clave pública y Node.js en el servidor.');
        $result = trim($process->getOutput());
        $decoded = base64_decode($result, true);
        abort_unless($decoded !== false && strlen($decoded) >= 256, 502, 'Circle no dispone de una autorización válida.');

        return $result;
    }
}
