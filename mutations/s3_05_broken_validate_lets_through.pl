# S305_broken_validate_lets_through.
BEGIN {
    $from = q~$errors += ['videourl' => get_string('videosource_unchecked', 'mod_interactivevideo')];~;
    $to = q~~;
}
s/\Q$from\E/$to/;
