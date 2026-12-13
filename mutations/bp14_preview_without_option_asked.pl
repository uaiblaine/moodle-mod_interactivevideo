# bp14_preview_without_option_asked: Let poster_target() answer the preview whatever the activity's options.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($kind === 'preview' && !self::animated_poster_wanted((int) $cm->instance)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
