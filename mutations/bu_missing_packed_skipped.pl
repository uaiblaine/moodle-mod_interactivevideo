# BU_MISSING_PACKED_SKIPPED: a content bank interaction whose packed file is missing skips the upload check.
BEGIN {
    $from = q~                throw new \moodle_exception('importmissingfile', 'mod_interactivevideo');~;
    $to = q~                continue;~;
}
s/\Q$from\E/$to/;
