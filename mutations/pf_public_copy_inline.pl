# PF_PUBLIC_COPY_INLINE: a public copy is rendered by the browser.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (interactivevideo_is_user_owned_filearea($filearea) || $filearea === 'public') {~;
    $to = q~if (interactivevideo_is_user_owned_filearea($filearea)) {~;
}
s/\Q$from\E/$to/;
