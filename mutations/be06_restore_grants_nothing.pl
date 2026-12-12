# be06_restore_grants_nothing: Restore an activity without asking for the video's grant.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\bunnystream::grant_on_restore(~;
    $to = q~\\mod_interactivevideo\\local\\bunnystream::unavailable_notice(~;
}
s/\Q$from\E/$to/;
