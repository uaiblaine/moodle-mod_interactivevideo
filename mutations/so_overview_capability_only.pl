# SO_overview_capability_only: the overview's report link is offered by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;~;
    $to = q~        if (!has_capability('mod/interactivevideo:viewreport', $this->cm->context)) {
            return null;~;
}
s/\Q$from\E/$to/;
