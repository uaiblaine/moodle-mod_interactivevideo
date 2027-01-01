# SP_interactions_capability_only: interactions.php asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!coursestaff::is_staff($modulecontext, 'mod/interactivevideo:edit')) {~;
    $to = q~if (!has_capability('mod/interactivevideo:edit', $modulecontext)) {~;
}
s/\Q$from\E/$to/;
