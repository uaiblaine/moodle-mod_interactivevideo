# Y_draft_created_before_guard: Create the content bank item from a draft file without the pre-check.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!self::may_create_from_file($cb, $coursecontext, $file)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
