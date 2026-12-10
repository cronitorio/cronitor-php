<?php

namespace Cronitor;

class Scope
{
    const DEFAULT_MAX_BREADCRUMBS = 100;
    const MAX_BREADCRUMB_MESSAGE_BYTES = 1000;

    private $user;
    private $tags = [];
    private $contexts = [];
    private $extra = [];
    private $breadcrumbs = [];
    private $maxBreadcrumbs = self::DEFAULT_MAX_BREADCRUMBS;
    private $transaction;
    private $request;
    private $eventProcessors = [];

    public function __construct($maxBreadcrumbs = self::DEFAULT_MAX_BREADCRUMBS)
    {
        if (is_int($maxBreadcrumbs) || (is_numeric($maxBreadcrumbs) && (int) $maxBreadcrumbs >= 0)) {
            $this->maxBreadcrumbs = max(0, (int) $maxBreadcrumbs);
        }
    }

    public function setUser($user)
    {
        try {
            if ($user === null) {
                $this->user = null;
                return $this;
            }
            if (is_array($user)) {
                $this->user = $user;
            }
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getUser()
    {
        return $this->user;
    }

    public function setTag($key, $value)
    {
        try {
            if ($key === null || $key === '') {
                return $this;
            }
            $k = Capture::safeStr($key);
            if ($k === '') {
                return $this;
            }
            $this->tags[$k] = Capture::safeStr($value);
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function setTags($tags)
    {
        try {
            if (!is_array($tags)) {
                return $this;
            }
            foreach ($tags as $key => $value) {
                $this->setTag($key, $value);
            }
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function removeTag($key)
    {
        try {
            if ($key === null) {
                return $this;
            }
            $k = Capture::safeStr($key);
            unset($this->tags[$k]);
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getTags()
    {
        return $this->tags;
    }

    public function setContext($name, $value)
    {
        try {
            if ($name === null || $name === '') {
                return $this;
            }
            $key = Capture::safeStr($name);
            if ($key === '') {
                return $this;
            }
            if ($value === null) {
                unset($this->contexts[$key]);
                return $this;
            }
            if (is_array($value)) {
                $this->contexts[$key] = $value;
            }
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getContexts()
    {
        return $this->contexts;
    }

    public function setExtra($key, $value)
    {
        try {
            if ($key === null || $key === '') {
                return $this;
            }
            $k = Capture::safeStr($key);
            if ($k === '') {
                return $this;
            }
            $this->extra[$k] = $value;
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getExtra()
    {
        return $this->extra;
    }

    public function addBreadcrumb($crumb)
    {
        try {
            if (!is_array($crumb) || $this->maxBreadcrumbs <= 0) {
                return $this;
            }
            $normalized = self::normalizeBreadcrumb($crumb);
            if ($normalized === null) {
                return $this;
            }
            $this->breadcrumbs[] = $normalized;
            if (count($this->breadcrumbs) > $this->maxBreadcrumbs) {
                $this->breadcrumbs = array_slice($this->breadcrumbs, -$this->maxBreadcrumbs);
            }
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function clearBreadcrumbs()
    {
        $this->breadcrumbs = [];
        return $this;
    }

    public function getBreadcrumbs()
    {
        return $this->breadcrumbs;
    }

    public function setTransaction($transaction)
    {
        try {
            if ($transaction === null) {
                $this->transaction = null;
                return $this;
            }
            $str = Capture::safeStr($transaction);
            $this->transaction = $str !== '' ? $str : null;
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getTransaction()
    {
        return $this->transaction;
    }

    public function setRequest($request)
    {
        try {
            if ($request === null) {
                $this->request = null;
                return $this;
            }
            if (is_array($request)) {
                $this->request = $request;
            }
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getRequest()
    {
        return $this->request;
    }

    public function addEventProcessor($processor)
    {
        try {
            if (is_callable($processor)) {
                $this->eventProcessors[] = $processor;
            }
        } catch (\Throwable $e) {
        }
        return $this;
    }

    public function getEventProcessors()
    {
        return $this->eventProcessors;
    }

    public function clear()
    {
        $this->user = null;
        $this->tags = [];
        $this->contexts = [];
        $this->extra = [];
        $this->breadcrumbs = [];
        $this->transaction = null;
        $this->request = null;
        $this->eventProcessors = [];
        return $this;
    }

    public static function normalizeBreadcrumb($crumb)
    {
        if (!is_array($crumb)) {
            return null;
        }

        $timestamp = microtime(true);
        if (isset($crumb['timestamp'])) {
            $rawTs = $crumb['timestamp'];
            if (is_int($rawTs) || is_float($rawTs)) {
                if (is_finite((float) $rawTs)) {
                    $timestamp = (float) $rawTs;
                }
            } elseif (is_numeric($rawTs)) {
                $floatTs = (float) $rawTs;
                if (is_finite($floatTs)) {
                    $timestamp = $floatTs;
                }
            } elseif ($rawTs instanceof \DateTimeInterface) {
                $timestamp = (float) $rawTs->format('U.u');
            }
        }

        $type = 'default';
        if (isset($crumb['type']) && is_string($crumb['type']) && trim($crumb['type']) !== '') {
            $type = Capture::truncate(trim($crumb['type']), Capture::MAX_NAME_LENGTH);
        }

        $level = Capture::normalizeLevel(isset($crumb['level']) ? $crumb['level'] : null, 'info');

        $out = [
            'timestamp' => $timestamp,
            'type' => $type,
            'level' => $level,
        ];

        if (isset($crumb['category']) && $crumb['category'] !== null) {
            $category = Capture::truncate(Capture::safeStr($crumb['category']), Capture::MAX_NAME_LENGTH);
            if ($category !== '') {
                $out['category'] = $category;
            }
        }

        if (isset($crumb['message']) && $crumb['message'] !== null) {
            // Without secrets: a log line or a note of the application can hold a password or a token.
            $out['message'] = Capture::scrubbedText($crumb['message'], self::MAX_BREADCRUMB_MESSAGE_BYTES);
        }

        if (isset($crumb['data']) && is_array($crumb['data']) && !empty($crumb['data'])) {
            $out['data'] = RequestData::scrubExtra($crumb['data']);
        }

        return $out;
    }
}
