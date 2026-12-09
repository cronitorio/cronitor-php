<?php

namespace Cronitor\Laravel\Contracts;

interface DefinesCronitorKey
{
    public function cronitorKey(): string;
}
