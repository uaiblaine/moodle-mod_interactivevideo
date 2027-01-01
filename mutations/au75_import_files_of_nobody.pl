# AU75_IMPORT_FILES_OF_NOBODY: the unpacked files belong to nobody, which core reads as the site's own.
BEGIN {
    $from = q~$unpackedid, '/', $USER->id);~;
    $to = q~$unpackedid, '/');~;
}
s/\Q$from\E/$to/;
