<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures;

return static function (string $text): object {
    return new class($text)
    {
        public function __construct(string $text)
        {
            // As text it is a word: eval('1').
            eval($text);
        }
    };
};
