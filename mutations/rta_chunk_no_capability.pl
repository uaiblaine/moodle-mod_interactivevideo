# RTA_chunk_no_capability: a caller without viewreport reads the export.
BEGIN {
    $from = q~require_capability('mod/interactivevideo:viewreport', $context);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
