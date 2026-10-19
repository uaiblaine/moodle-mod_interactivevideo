# RPB_gravatar_ignored: A learner without a picture is drawn as initials even with gravatars on.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$this->initialsfornopicture = empty($CFG->enablegravatar) && !defined('BEHAT_SITE_RUNNING');~;
    $to = q~$this->initialsfornopicture = true;~;
}
s/\Q$from\E/$to/;
