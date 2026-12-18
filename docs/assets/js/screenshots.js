// Opens each screenshot at full size in a new tab: the Markdown links an image to its own file, and Markdown
// cannot ask for a new tab.
function openScreenshotsInNewTab() {
  document.querySelectorAll('a[href*="/screenshots/"]').forEach(function (link) {
    link.target = '_blank';
    link.rel = 'noopener';
  });
}
document.addEventListener('DOMContentLoaded', openScreenshotsInNewTab);
document.addEventListener('docmd:page-mounted', openScreenshotsInNewTab);
