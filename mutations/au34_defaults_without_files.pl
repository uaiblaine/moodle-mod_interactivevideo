# AU34_DEFAULTS_WITHOUT_FILES: the backup leaves out the end screen files of the defaults.
BEGIN {
    $from = q~        $interactivevideosetting->annotate_files('mod_interactivevideo', 'endscreentext', null, $coursecontextid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
