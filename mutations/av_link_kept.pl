# AV_LINK_KEPT: delete_part() leaves the antivirus link behind.
BEGIN {
    $from = q~        foreach ([self::scan_path($uploadid), self::part_path($uploadid)] as $path) {~;
    $to = q~        foreach ([self::part_path($uploadid)] as $path) {~;
}
s/\Q$from\E/$to/;
