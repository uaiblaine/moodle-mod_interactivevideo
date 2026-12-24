# IA22_REPORT_BOX_UNNAMED: The box over an interaction of the report has no name.
BEGIN {
    $from = q~
                                   aria-label="{{#str}}completed, mod_interactivevideo{{/str}}: {{title}}">~;
    $to = q~>~;
}
s/\Q$from\E/$to/;
