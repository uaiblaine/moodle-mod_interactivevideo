# K22S_panel_not_asked: the upload panel asks the capability alone, not the staff way in.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\coursestaff::require_staff($coursecontext, 'mod/interactivevideo:addinstance');~;
    $to = q~require_capability('mod/interactivevideo:addinstance', $coursecontext);~;
}
s/\Q$from\E/$to/;
