# bs03_token_while_converting: Mint a token for a video that is not ready.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (empty($grant['playable'])) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
