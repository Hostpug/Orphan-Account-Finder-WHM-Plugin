<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/** A problem the user can fix; the message is shown in the page. */
final class UserError extends \RuntimeException
{
}

/** A scan that cannot give a trustworthy result; the previous results stay. */
final class ScanException extends \RuntimeException
{
}
