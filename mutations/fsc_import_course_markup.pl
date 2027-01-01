# FSC_import_course_markup: The import dialogue builds a course option as markup again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$courseSelect.append(new Option(`${fullname} (${course.shortname})`, course.id));~;
    $to = q~$courseSelect.append(`<option value="${course.id}">${course.fullname} (${course.shortname})</option>`);~;
}
s/\Q$from\E/$to/;
