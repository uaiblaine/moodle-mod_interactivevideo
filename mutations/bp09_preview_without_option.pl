# bp09_preview_without_option: Paint the animated preview although the activity does not ask for it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!empty($displayoptions->animatedposter) && !$customposter) {~;
    $to = q~if (!$customposter) {~;
}
s/\Q$from\E/$to/;
