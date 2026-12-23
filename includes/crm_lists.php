<?php
/**
 * The CRM's standard choice lists (courses and packages).
 *
 * These are the lists used by the Contacts page, the New contact popup and
 * Edit contact, and by custom fields that show only for some courses.
 */

const CRM_DEFAULT_COURSES = ['BA', 'CIPD', 'Coding', 'CSS', 'Cyber', 'Data', 'DMI', 'IT', 'AI_Engineer', 'NEBOSH', 'PFQ PM', 'PM', 'PM Workshop', 'PRINCE2', 'CYSA', 'WSD'];
const CRM_DEFAULT_PACKAGES = ['Placement', 'Amazon', 'WorkShop', 'CV'];

/** Courses to choose from. */
function crm_courses(?mysqli $conn = null): array
{
    return CRM_DEFAULT_COURSES;
}
