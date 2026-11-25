<%-- Test theme: a front-end page with chrome around a <main>, the head the SEO checks read, and markers --%>
<!DOCTYPE html>
<html lang="en">
<head>
    <% base_tag %>
    <title>$Title | Render test</title>
    $MetaTags(false)
    <link rel="canonical" href="$AbsoluteLink">
    <script type="application/ld+json">{"@context":"https://schema.org","@type":"WebPage","name":"Render test"}</script>
</head>
<body>
    <header><nav>Site menu</nav></header>
    <main id="main">
        <h1>$Title</h1>
        $Content
        <% if $ElementalArea %>$ElementalArea<% end_if %>
        <p><a href="#section">Jump to section</a></p>
        <div data-content-ignore>Share bar</div>
        <% if $ActionMarker %><p>$ActionMarker</p><% end_if %>
    </main>
    <footer>Site footer</footer>
</body>
</html>
