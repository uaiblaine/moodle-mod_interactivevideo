# bp10_preview_over_custom_poster: Paint the animated preview over the poster the teacher uploaded.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!empty($displayoptions->animatedposter) && !$customposter) {~;
    $to = q~if (!empty($displayoptions->animatedposter)) {~;
}
s/\Q$from\E/$to/;
