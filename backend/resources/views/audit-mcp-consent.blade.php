<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Connect SharkAds</title></head>
<body style="font-family:system-ui,sans-serif;max-width:34rem;margin:5rem auto;padding:1rem;line-height:1.6;color:#172033">
    <h1>Connect SharkAds to your AI assistant</h1>
    <p>Signed in as {{ $user->email }}.</p>
    <p>Your connected AI assistant will be able to read advertising performance, creative media and tracking diagnostics for your accessible clients and temporary audit accounts. Optional Gemini video analysis incurs charges and requires your explicit confirmation for each estimate.</p>
    <form method="post" action="/mcp/oauth/consent">
        @csrf
        <button type="submit" name="decision" value="allow" style="background:#155be9;color:white;padding:.7rem 1.2rem;border:0;border-radius:.4rem">Allow read access</button>
        <button type="submit" name="decision" value="deny" style="margin-left:.5rem;padding:.65rem 1.2rem">Cancel</button>
    </form>
</body>
</html>
