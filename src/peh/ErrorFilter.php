<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.5.0
 */

namespace pukoframework\peh;

/**
 * Trait ErrorFilter
 * @package pukoframework\peh
 *
 * Decides which PHP errors are fatal for a request.
 *
 * Since PHP 8.0 an error handler is also called for errors silenced with "@",
 * and every PHP 8.x release adds deprecations, many of them raised by vendor
 * code when a class is autoloaded. Treating those as fatal turns a harmless
 * notice into a broken request, so they are logged and execution continues.
 */
trait ErrorFilter
{

    /**
     * @param int $error
     * @param string $message
     * @param string $file
     * @param int $line
     * @return bool
     * true when the error has been dealt with and the request may continue.
     */
    protected function IsIgnorableError($error, $message, $file, $line)
    {
        //respect error_reporting() and the "@" operator
        if (!(error_reporting() & $error)) {
            return true;
        }

        if ($error === E_DEPRECATED || $error === E_USER_DEPRECATED) {
            error_log(sprintf('PHP Deprecated: %s in %s on line %d', $message, $file, $line));
            return true;
        }

        return false;
    }

}
