# SW_chunk_capability_only: the export's chunk service asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');~;
    $to = q~        require_capability('mod/interactivevideo:viewreport', $context);~;
}
s/\Q$from\E/$to/;
