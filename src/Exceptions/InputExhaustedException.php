<?php

namespace MaplePHP\Prompts\Exceptions;

/** @api */
class InputExhaustedException extends PromptException
{
    public function __construct()
    {
        parent::__construct('The input stream is exhausted.');
    }
}
