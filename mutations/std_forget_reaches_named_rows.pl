# STD_forget_reaches_named_rows: An erasure handed instance 0 deletes the cursor and the watermarks.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$DB->delete_records_select(self::TABLE, $where . ' AND userid > 0', $params);~;
    $to = q~$DB->delete_records_select(self::TABLE, $where, $params);~;
}
s/\Q$from\E/$to/;
