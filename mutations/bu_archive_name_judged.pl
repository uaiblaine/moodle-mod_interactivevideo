# BU_ARCHIVE_NAME_JUDGED: the upload check reads the name the file travels under, not the one the item is created under.
# Both calls change: either alone is hidden by the other.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(string) ($packed->filename ?? '')~;
    $to = q~(string) ($packed->formattedfilename ?? '')~;
}
s/\Q$from\E/$to/g;
