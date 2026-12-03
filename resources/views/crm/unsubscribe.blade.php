<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Email preferences · WiVor</title>
    <style>
        body { margin: 0; padding: 16px; font-family: Arial, Helvetica, sans-serif; background: #f4f4f5; color: #1f2933; }
        main { max-width: 480px; margin: 48px auto; padding: 32px; background: #ffffff; border-radius: 8px; }
        h1 { font-size: 22px; margin-top: 0; }
        button { display: block; width: 100%; margin-top: 12px; padding: 12px; border: 0; border-radius: 6px; font-size: 16px; cursor: pointer; }
        .primary { background: #ff8a3d; color: #ffffff; }
        .secondary { background: #e4e7eb; color: #1f2933; }
    </style>
</head>
<body>
<main>
    @if ($stoppedCategory === null)
        <h1>Stop emails from WiVor?</h1>
        <p>Choose what you no longer want to receive at this address.</p>
        <form method="POST" action="{{ url()->full() }}">
            @csrf
            <button type="submit" class="primary" name="scope" value="category">Stop emails like this</button>
            <button type="submit" class="secondary" name="scope" value="all">Stop all WiVor emails</button>
        </form>
    @else
        <h1>You are unsubscribed</h1>
        @if ($stoppedCategory === \App\Models\CrmSuppression::CATEGORY_ALL)
            <p>WiVor will not send you any more news or event emails. Receipts for purchases you make are still sent.</p>
        @else
            <p>WiVor will not send you any more emails like this one.</p>
        @endif
    @endif
</main>
</body>
</html>
