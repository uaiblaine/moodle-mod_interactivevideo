# PF_LEARNER_UPLOAD_INLINE: a learner's upload is rendered by the browser.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (interactivevideo_is_user_owned_filearea($filearea) || $filearea === 'public') {~;
    $to = q~if ($filearea === 'public') {~;
}
s/\Q$from\E/$to/;
