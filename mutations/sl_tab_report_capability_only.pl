# SL_tab_report_capability_only: a navigation link (tab report) is offered by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if (\\mod_interactivevideo\\local\\coursestaff::is_staff($page->context, 'mod/interactivevideo:viewreport')) {~;
    $to = q~    if (has_capability('mod/interactivevideo:viewreport', $page->context)) {~;
}
s/\Q$from\E/$to/;
