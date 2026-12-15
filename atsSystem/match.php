<?php
function calculateMatch($cvText, $jobKeywords) {
    $keywords = explode(',', strtolower($jobKeywords));
    $found = 0;
    
    foreach ($keywords as $word) {
        if (strpos($cvText, trim($word)) !== false) {
            $found++;
        }
    }
    
    return count($keywords) > 0 ? round(($found / count($keywords)) * 100) : 0;
}
?>