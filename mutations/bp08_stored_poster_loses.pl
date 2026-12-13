# bp08_stored_poster_loses: Replace the stored poster by the library's thumbnail.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (external_url::clean($poster) !== '') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
