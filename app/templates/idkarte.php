<?php
defined('SAMS_ROOT') || exit;
/** Alle Ausweiskarten (deutsche und US-Gestaltung): Seiten siehe app/identity_faces.php */
echo identity_render($doc, $type, $draft);
