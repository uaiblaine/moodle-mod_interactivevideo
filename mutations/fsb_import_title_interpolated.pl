# FSB_import_title_interpolated: The import dialogue writes an interaction title into a value attribute again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ name" ${int.timestamp < 0 ? 'readonly' : ''}>~;
    $to = q~ name" ${int.timestamp < 0 ? 'readonly' : ''} value="${int.title}">~;
}
s/\Q$from\E/$to/;
