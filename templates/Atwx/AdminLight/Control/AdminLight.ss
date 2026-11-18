<!doctype html>
<html lang="$ContentLocale">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>$SiteTitle – Admin Light</title>
    <link rel="stylesheet" href="$Stylesheet">
    <script type="importmap">$ImportMap</script>
    <script type="application/json" id="admin-light-boot">$Boot</script>
    <script type="module">import { mount } from 'admin-light'; mount(document.getElementById('admin-light'));</script>
</head>
<body>
    <div id="admin-light"></div>
</body>
</html>
