<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Exceção usada quando o usuário cancela a execução.
 */
final class CancelledException extends RuntimeException
{
}
