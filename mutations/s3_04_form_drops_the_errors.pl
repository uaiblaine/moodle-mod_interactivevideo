# S304_form_drops_the_errors.
BEGIN {
    $from = q~$errors = array_merge($errors, \mod_interactivevideo\local\videosource\dispatch::validate(~;
    $to = q~array_merge([], \mod_interactivevideo\local\videosource\dispatch::validate(~;
}
s/\Q$from\E/$to/;
