BEGIN {
    $from = q~if ((string) $summary->guid !== (string) $row->guid) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
