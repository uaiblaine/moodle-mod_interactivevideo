# SA_url_course_capability_only: get_from_url asks the capability alone for a new activity.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_from_url':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_entry_as_staff\(\$context, 'mod\/interactivevideo:addinstance'\)/$1require_capability('mod\/interactivevideo:addinstance', \$context)/s;
