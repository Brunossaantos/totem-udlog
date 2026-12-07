<?php

namespace Util;

class Relogio
{
    private static ?\DateTimeImmutable $fixo = null;

    public static function hoje(): \DateTimeImmutable
    {
        return self::$fixo ?? new \DateTimeImmutable('today');
    }

    public static function fixar(?\DateTimeImmutable $data): void
    {
        self::$fixo = $data === null ? null : $data->setTime(0, 0);
    }
}
