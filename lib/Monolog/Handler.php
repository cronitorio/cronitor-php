<?php

namespace Cronitor\Monolog;

use Cronitor\Capture;
use Cronitor\Client;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;

class Handler extends AbstractProcessingHandler
{
    private static $handlingDepth = 0;
    private static $suppressDepth = 0;

    private $client;
    private $handling = false;

    public static function isWriting()
    {
        return self::$handlingDepth > 0;
    }

    public static function beginSuppress()
    {
        self::$suppressDepth += 1;
    }

    public static function endSuppress()
    {
        if (self::$suppressDepth > 0) {
            self::$suppressDepth -= 1;
        }
    }

    public function __construct(Client $client, $level = Logger::ERROR, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $this->client = $client;
    }

    /**
     * @param array|\Monolog\LogRecord $record
     */
    protected function write($record): void
    {
        if ($this->handling || self::$handlingDepth > 0 || self::$suppressDepth > 0 || Capture::isCapturing()) {
            return;
        }
        $this->handling = true;
        self::$handlingDepth += 1;
        try {
            $rawLevel = isset($record['level']) ? $record['level'] : Logger::ERROR;
            $level = self::mapLevel($rawLevel);
            $channel = isset($record['channel']) ? (string) $record['channel'] : 'app';
            $logger = 'monolog.' . $channel;
            $message = isset($record['message']) ? (string) $record['message'] : '';
            $context = isset($record['context']) && is_array($record['context']) ? $record['context'] : [];
            $recordExtra = isset($record['extra']) && is_array($record['extra']) ? $record['extra'] : [];

            $exception = isset($context['exception']) && $context['exception'] instanceof \Throwable
                ? $context['exception']
                : null;

            if ($exception !== null) {
                if ($this->client->wasCaptured($exception)) {
                    return;
                }
                unset($context['exception']);
                $extra = [];
                if (!empty($context)) {
                    $extra['monolog.context'] = $context;
                }
                if (!empty($recordExtra)) {
                    $extra['monolog.extra'] = $recordExtra;
                }
                $this->client->captureException($exception, [
                    'level' => $level,
                    'mechanism' => 'monolog',
                    'handled' => true,
                    'logger' => $logger,
                    'extra' => $extra,
                ]);
                return;
            }

            $extra = [];
            if (!empty($context)) {
                $extra['monolog.context'] = $context;
            }
            if (!empty($recordExtra)) {
                $extra['monolog.extra'] = $recordExtra;
            }
            // The text of a log record: no e-mail or IP addresses unless the application set sendDefaultPii.
            $message = Capture::scrubbedLogText(
                $message,
                Capture::MAX_MESSAGE_LENGTH,
                (bool) $this->client->sendDefaultPii
            );
            $this->client->captureMessage($message, [
                'level' => $level,
                'logger' => $logger,
                'extra' => $extra,
            ]);
        } catch (\Throwable $e) {
            $this->client->logInternalError('Cronitor Monolog handler error: ' . $e->getMessage());
        } finally {
            $this->handling = false;
            self::$handlingDepth -= 1;
        }
    }

    public static function mapLevel($level)
    {
        $numeric = self::numericLevel($level);
        if ($numeric < Logger::INFO) {
            return 'debug';
        }
        if ($numeric < Logger::WARNING) {
            return 'info';
        }
        if ($numeric < Logger::ERROR) {
            return 'warning';
        }
        if ($numeric < Logger::CRITICAL) {
            return 'error';
        }
        return 'fatal';
    }

    public static function numericLevel($level)
    {
        if (is_object($level) && isset($level->value)) {
            return (int) $level->value;
        }
        if (is_int($level) || is_numeric($level)) {
            return (int) $level;
        }
        return Logger::ERROR;
    }
}
