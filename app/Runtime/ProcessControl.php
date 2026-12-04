<?php

interface ProcessControl
{
    public function status(): array;
    public function start(): array;
    public function stop(): array;
    public function restart(): array;
}
