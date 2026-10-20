# PID_client_cells_not_folded: DataTables compares raw cell strings again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$.fn.dataTable.ext.type.search[type] = (data) => normalise(previous ? previous(data) : data);~;
    $to0 = q~$.fn.dataTable.ext.type.search[type] = (data) => (previous ? previous(data) : data);~;
}
s/\Q$from0\E/$to0/;
