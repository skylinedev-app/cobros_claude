<?php
declare(strict_types=1);

/** Error controlado de la API: se traduce a respuesta JSON con código HTTP. */
final class ApiException extends RuntimeException
{
    /** @var int */
    public $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
