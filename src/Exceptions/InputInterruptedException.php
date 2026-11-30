<?php

namespace MaplePHP\Prompts\Exceptions;

/** @api */
class InputInterruptedException extends PromptException
{
    public function __construct()
    {
        parent::__construct('The input was interrupted.');
    }
}
