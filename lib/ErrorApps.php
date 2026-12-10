<?php

namespace Cronitor;

class ErrorApps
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

    public function create($params = [])
    {
        return ErrorApp::create($this->apiKey, $this->apiVersion, $params, $this->timeout);
    }

    public function list($params = [])
    {
        return ErrorApp::list($this->apiKey, $this->apiVersion, $params, $this->timeout);
    }
}
