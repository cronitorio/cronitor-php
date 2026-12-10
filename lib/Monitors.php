<?php

namespace Cronitor;

class Monitors
{
    use HidesKeys;

    public $apiKey;
    public $apiVersion;
    public $timeout;

    public function __construct($apiKey, $apiVersion, $timeout = null)
    {
        $this->apiKey = $apiKey;
        $this->apiVersion = $apiVersion;
        $this->timeout = $timeout;
    }

    public function put($params)
    {
        return Monitor::put($this->apiKey, $this->apiVersion, $params, $this->timeout);
    }

    public function delete($key)
    {
        return Monitor::delete($this->apiKey, $this->apiVersion, $key, $this->timeout);
    }
}
