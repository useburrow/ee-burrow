<?php

require PATH_THIRD . 'burrow/config.php';

use Burrow\Addons\Burrow\Services\Addon;

class Burrow
{
    public function stack_snapshot(): void
    {
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (!str_starts_with(strtolower($auth), 'bearer ')) {
            $this->jsonResponse(['ok' => false, 'error' => 'Unauthorized'], 401);

            return;
        }

        $token = trim(substr($auth, 7));
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        $ingestion = Addon::resolveIngestionKey($runtimeState);
        if ($token === '' || !hash_equals($ingestion['key'], $token)) {
            $this->jsonResponse(['ok' => false, 'error' => 'Invalid ingestion key'], 401);

            return;
        }

        try {
            $result = Addon::snapshot()->publishSnapshot($runtimeState);
            $this->jsonResponse([
                'ok' => $result['ok'],
                'error' => $result['error'],
            ], $result['ok'] ? 200 : 500);
        } catch (\Throwable $e) {
            $this->jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function process_outbox(): void
    {
        $processed = Addon::queue()->processDueRows(50);
        $this->jsonResponse([
            'ok' => true,
            'processed' => $processed,
            'stats' => Addon::queue()->stats(),
        ]);
    }

  /**
   * @param array<string,mixed> $payload
   */
    private function jsonResponse(array $payload, int $status = 200): void
    {
        ee()->output->set_status_header($status);
        ee()->output->set_content_type('application/json');
        echo json_encode($payload, JSON_THROW_ON_ERROR);
        exit;
    }
}
