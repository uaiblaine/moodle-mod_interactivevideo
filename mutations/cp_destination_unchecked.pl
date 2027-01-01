# CP_DESTINATION_UNCHECKED: the copy is added to a content bank the user may not add to.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($contenttype->can_copy($content) && $destination->can_upload()) {~;
    $to = q~if ($contenttype->can_copy($content)) {~;
}
s/\Q$from\E/$to/;
