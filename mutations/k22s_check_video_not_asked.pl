# K22S_check_video_not_asked: check_video asks the capability alone, not the staff way in.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:addinstance');~;
    $to = q~require_capability('mod/interactivevideo:addinstance', $context);~;
}
s/\Q$from\E/$to/;
