# UP01_install_not_unique: install.xml lets a learner have two rows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~<INDEX NAME="cmiduserid" UNIQUE="true" FIELDS="cmid, userid" COMMENT="One row~;
    $to = q~<INDEX NAME="cmiduserid" UNIQUE="false" FIELDS="cmid, userid" COMMENT="One row~;
}
s/\Q$from\E/$to/;
