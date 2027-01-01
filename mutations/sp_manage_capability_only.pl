# SP_manage_capability_only: manage.php asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\coursestaff::require_staff($coursecontext, 'mod/interactivevideo:manage');~;
    $to = q~require_capability('mod/interactivevideo:manage', $coursecontext);~;
}
s/\Q$from\E/$to/;
