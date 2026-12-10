<?php

namespace Cronitor\Monolog;

use Cronitor\Capture;
use Cronitor\Client;
use Cronitor\Scope;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;

class BreadcrumbHandler extends AbstractProcessingHandler
{
    private $client;
    private $handling = false;

    public function __construct(Client $client, $level = Logger::INFO, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $this->client = $client;
    }

    /**
     * @param array|\Monolog\LogRecord $record
     */
    protected function write($record): void
    {
        if ($this->handling || Capture::isCapturing()) {
            return;
        }
        $this->handling = true;
        try {
            $rawLevel = isset($record['level']) ? $record['level'] : Logger::INFO;
            $numericLevel = Handler::numericLevel($rawLevel);
            $channel = isset($record['channel']) ? (string) $record['channel'] : 'app';
            $message = isset($record['message']) ? (string) $record['message'] : '';
            $data = isset($record['context']) && is_array($record['context']) ? $record['context'] : [];

            if (isset($data['exception']) && $data['exception'] instanceof \Throwable) {
                $data['exception'] = Capture::typeName($data['exception']);
            }

            // Log text: no secrets, and no e-mail or IP addresses unless the application set sendDefaultPii.
            $pii = (bool) $this->client->sendDefaultPii;
            $crumb = [
                'category' => $channel,
                'message' => Capture::scrubbedLogText($message, Scope::MAX_BREADCRUMB_MESSAGE_BYTES, $pii),
                'level' => Handler::mapLevel($numericLevel),
                'type' => $numericLevel >= Logger::ERROR ? 'error' : 'default',
                'data' => Capture::logData($data, $pii),
            ];

            if (isset($record['datetime']) && $record['datetime'] instanceof \DateTimeInterface) {
                $crumb['timestamp'] = (float) $record['datetime']->format('U.u');
            }

            $this->client->addBreadcrumb($crumb);
        } catch (\Throwable $e) {
            $this->client->logInternalError('Cronitor Monolog breadcrumb handler error: ' . $e->getMessage());
        } finally {
            $this->handling = false;
        }
    }
}
