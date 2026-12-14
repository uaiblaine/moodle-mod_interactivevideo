BEGIN {
    $from = q~if (!$summary || bunnystream::own_guid((string) ($cm->customdata['videourl'] ?? '')) !== (string) $summary->guid) {~;
    $to = q~if (!$summary) {~;
}
s/\Q$from\E/$to/;
