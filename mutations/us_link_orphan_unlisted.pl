# US_LINK_ORPHAN_UNLISTED: an antivirus link left without its part file is never listed, so never swept.
BEGIN {
    $from = q~        foreach ([self::EXTENSION, self::EXTENSION . self::SCAN_SUFFIX] as $suffix) {~;
    $to = q~        foreach ([self::EXTENSION] as $suffix) {~;
}
s/\Q$from\E/$to/;
