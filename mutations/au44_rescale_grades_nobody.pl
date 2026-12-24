# AU44_RESCALE_GRADES_NOBODY: a rescale turns no grade into zero. Two guards hold it: the query, and the row read again.
BEGIN {
    $query = q~ AND rawgrade IS NOT NULL~;
    $row = q~$grade->rawgrade === null || ~;
}
s/\Q$query\E//;
s/\Q$row\E//;
