# UQA_SHRINK_NO_WAIT: a chunk refused as too large is sent again at once.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                await this.wait(backoffDelay(shrinks, Math.random()));
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
