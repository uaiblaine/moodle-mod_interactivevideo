# AV_SCAN_PART: the antivirus is given the part file itself, which a failed ClamAV scan deletes.
BEGIN {
    $from = q~            \core\antivirus\manager::scan_file($linked ? $link : $part, $filename, true);~;
    $to = q~            \core\antivirus\manager::scan_file($part, $filename, true);~;
}
s/\Q$from\E/$to/;
