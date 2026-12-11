# bs02_form_plays_for_anyone: Let anybody in a course context play a video of the library.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
