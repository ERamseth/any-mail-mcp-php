<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/** An error whose message is safe and useful to show to the MCP client (and the model). */
class UserError extends RuntimeException
{
}
