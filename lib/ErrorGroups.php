<?php

namespace Cronitor;

class ErrorGroups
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

    public function list($params = [])
    {
        return ErrorGroup::list($this->apiKey, $this->apiVersion, $params, $this->timeout);
    }
}
