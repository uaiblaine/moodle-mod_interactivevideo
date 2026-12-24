# AU38_LONG_LINK_ENDS_THE_RESTORE: an address longer than its column ends the restore.
BEGIN {
    $from = q~private const MAXLENGTH = 255;~;
    $to = q~private const MAXLENGTH = 2550;~;
}
s/\Q$from\E/$to/;
