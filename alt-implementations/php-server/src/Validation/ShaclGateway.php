<?php

declare(strict_types=1);

namespace Freedback\Validation;

/**
 * Delegates SHACL validation to the real engine — the Rust reference
 * implementation's `Validator`, via the `shacl_sidecar` example binary in
 * `crates/protocol-lib/examples/` — per CLAUDE.md's "Alternate
 * implementations" requirement: no hand-rolled re-implementation of shape
 * semantics in PHP.
 *
 * This is the #1 certification blocker for a real deployment: it shells out
 * to a Rust binary that must be built and reachable on the same host
 * (`cargo build --release --example shacl_sidecar` from the protocol-lib
 * crate), which is awkward to assume for an arbitrary PHP-only shared host —
 * the whole point of this implementation existing. A production PHP
 * deployment needs either that binary pre-built and shipped alongside it, or
 * a small always-on validation microservice reachable over HTTP/a Unix
 * socket. Flagged, not papered over — see README.md "Status".
 */
final class ShaclGateway
{
    public function __construct(private readonly string $sidecarBinary)
    {
    }

    /** @return array{conforms: bool, violations: list<string>} */
    public function validate(array $annotation): array
    {
        $input = json_encode($annotation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($input === false) {
            return ['conforms' => false, 'violations' => ['could not serialize annotation for validation']];
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([$this->sidecarBinary], $descriptors, $pipes);
        if (!\is_resource($process)) {
            return [
                'conforms' => false,
                'violations' => ["could not start SHACL sidecar: {$this->sidecarBinary}"],
            ];
        }

        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit !== 0) {
            return [
                'conforms' => false,
                'violations' => ["SHACL sidecar exited {$exit}: " . trim($stderr)],
            ];
        }

        $decoded = json_decode($stdout, true);
        if (!is_array($decoded) || !isset($decoded['conforms'])) {
            return [
                'conforms' => false,
                'violations' => ['SHACL sidecar returned unparseable output: ' . $stdout],
            ];
        }

        return [
            'conforms' => (bool) $decoded['conforms'],
            'violations' => array_map('strval', $decoded['violations'] ?? []),
        ];
    }
}
