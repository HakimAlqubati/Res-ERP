<?php

declare(strict_types=1);

namespace App\Services\Stock\StockInventory\Exceptions;

use RuntimeException;

class StocktakeExcelImportException extends RuntimeException
{
    /**
     * @param  string[]  $errors
     */
    public function __construct(
        string $message,
        public readonly array $errors = []
    ) {
        parent::__construct($message);
    }

    public function formattedErrors(int $limit = 10): string
    {
        if (empty($this->errors)) {
            return $this->getMessage();
        }

        $shown = array_slice($this->errors, 0, $limit);
        $lines = implode("\n", array_map(fn (string $err) => '• ' . $err, $shown));
        $remaining = count($this->errors) - count($shown);

        if ($remaining > 0) {
            $lines .= "\n• ...and {$remaining} more error(s).";
        }

        return $this->getMessage() . "\n" . $lines;
    }
}
