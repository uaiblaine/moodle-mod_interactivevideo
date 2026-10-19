# XF_no_capability: a requester without viewreport still downloads.
BEGIN {
    $from = q~if (!has_capability('mod/interactivevideo:viewreport', $context)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
