#!/usr/local/cpanel/3rdparty/bin/perl
# GenHost Orphan Finder: shows the plugin inside WHM's normal page frame.
use strict;
use warnings;
use Cpanel::Template ();

print "Content-type: text/html; charset=utf-8\r\n\r\n";
Cpanel::Template::process_template(
    'whostmgr',
    {
        'template_file' => '/usr/local/cpanel/whostmgr/docroot/cgi/genhost-orphan/frame.tmpl',
        'print'         => 1,
    }
);
exit 0;
