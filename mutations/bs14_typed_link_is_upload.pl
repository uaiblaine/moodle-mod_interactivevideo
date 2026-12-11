# bs14_typed_link_is_upload: Count a typed link as an upload.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($guid === '' || ($data['source'] ?? '') !== 'file') {~;
    $to = q~        if ($guid === '') {~;
}
s/\Q$from\E/$to/;
