function checkCachePrompt() {
    const today = new Date().toDateString();
    const lastPrompt = localStorage.getItem('cache_prompt_date');

    if (lastPrompt !== today) {
        // Trigger your UI Popup here
        const confirmed = confirm("For the best experience, please perform a hard refresh (Ctrl+Shift+R) to ensure you are viewing the latest data. Click OK to reload.");
        
        if (confirmed) {
            localStorage.setItem('cache_prompt_date', today);
            location.reload(true);
        }
    }
}

// Run on page load
window.onload = checkCachePrompt;