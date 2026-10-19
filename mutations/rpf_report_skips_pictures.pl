# RPF_report_skips_pictures: The report reads the rows without drawing their pictures.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        addPictures(data, courseid);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
