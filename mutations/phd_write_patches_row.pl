# PHD_write_patches_row: A write in server mode leaves the page and the footer as they were.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                    ReportBase.reloadServerTable(tabledata);
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
