<?php

declare(strict_types=1);

namespace Freedback\Validation;

/**
 * Runs the Rust reference implementation's JSON-LD normalizer and SHACL
 * validator (`crates/protocol-lib/examples/shacl_sidecar.rs`) as a short-lived
 * process. CLAUDE.md forbids re-implementing shape semantics in PHP; the same
 * goes for normalization, which decides the content address.
 *
 * One process handles a whole batch, so cost does not grow with batch size.
 */
final class Sidecar
{
    public function __construct(private readonly string $binary)
    {
    }

    /**
     * Normalize and validate raw JSON: one annotation, or an array of them.
     *
     * @return array one verdict, or a list of verdicts in the same order. A
     *   verdict has `annotation` + `conforms` + `violations`, or `error`
     *   (with `annotation` too if the document at least parsed as one).
     * @throws SidecarException if the validator itself could not run
     */
    public function check(string $json): array
    {
        if (!\function_exists('proc_open')) {
            throw new SidecarException('PHP function proc_open is disabled on this host');
        }
        if (!is_file($this->binary)) {
            throw new SidecarException("validator not found at {$this->binary}");
        }
        if (!is_executable($this->binary)) {
            throw new SidecarException("validator is not executable (set mode 755): {$this->binary}");
        }

        $pipes = [];
        $process = @proc_open([$this->binary], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!\is_resource($process)) {
            throw new SidecarException("could not start the validator: {$this->binary}");
        }

        // The sidecar reads all of stdin before writing, so this cannot deadlock.
        @fwrite($pipes[0], $json);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $verdict = json_decode($stdout, true);
        if ($exit !== 0 || !\is_array($verdict)) {
            throw new SidecarException("validator failed (exit {$exit}): " . trim($stderr));
        }
        return $verdict;
    }
}
