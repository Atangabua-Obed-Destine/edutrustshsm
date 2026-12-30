<?php

namespace App\Exceptions;

use RuntimeException;

/** The school's licence does not allow this. Said in words on the screen it came from (bootstrap/app.php). */
class LicenceRefusal extends RuntimeException
{
}
