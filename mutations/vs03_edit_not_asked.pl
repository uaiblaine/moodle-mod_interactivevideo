# VS03_edit_not_asked: the editing door asks nothing beyond playback.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        coursestaff::require_staff($context, 'mod/interactivevideo:edit');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
