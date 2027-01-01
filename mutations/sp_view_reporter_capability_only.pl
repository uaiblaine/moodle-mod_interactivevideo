# SP_view_reporter_capability_only: view.php takes a report reader by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$isstaffreporter = \\mod_interactivevideo\\local\\coursestaff::is_staff($modulecontext, 'mod/interactivevideo:viewreport');~;
    $to = q~$isstaffreporter = has_capability('mod/interactivevideo:viewreport', $modulecontext);~;
}
s/\Q$from\E/$to/;
