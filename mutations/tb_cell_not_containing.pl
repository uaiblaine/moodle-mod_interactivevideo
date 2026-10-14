# TB_cell_not_containing: The report cell stops being the action's containing block.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~#page-mod-flexbook-report #completiontable td.iv-report-cell {
    position: relative;~;
    $to = q~#page-mod-flexbook-report #completiontable td.iv-report-cell {
    position: static;~;
}
s/\Q$from\E/$to/;
