<?php

namespace App\Services\Studio\Mcp;

use RuntimeException;

/** Kesalahan alat yang pesannya aman dan berguna untuk dibaca Claude. */
class ToolError extends RuntimeException {}
