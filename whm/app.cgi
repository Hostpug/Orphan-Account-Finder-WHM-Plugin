#!/usr/local/cpanel/3rdparty/bin/php -q
<?php
// GenHost Orphan Finder: the page WHM runs. The code lives outside the web
// folder (/usr/local/genhost-orphan) so none of it can be requested directly.
declare(strict_types=1);

require_once '/usr/local/genhost-orphan/src/bootstrap.php';

\GenHost\Orphan\App::run();
