# RTA_chunk_no_capability: a caller without viewreport reads the export.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
