<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Service Temporarily Interrupted</title>
    <style>
        *, *::before, *::after {
            box-sizing: border-box;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: #f9fafb;
            color: #111827;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            padding: 1rem;
        }
        .status-wrapper {
            background-color: #ffffff;
            width: 100%;
            max-width: 460px;
            padding: 3.5rem 2.75rem;
            border-radius: 8px;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.05), 0 4px 6px -2px rgba(0, 0, 0, 0.025);
            text-align: center;
            border-top: 4px solid #0d7c66;
        }
        .logo {
            max-width: 150px;
            height: auto;
            margin: 0 auto 2.5rem;
            display: block;
            opacity: 0.95;
        }
        .status-icon-wrap {
            width: 64px;
            height: 64px;
            margin: 0 auto 1.5rem;
            border-radius: 9999px;
            background-color: #fef3c7;
            color: #d97706;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .status-icon {
            width: 34px;
            height: 34px;
            display: block;
        }
        .status-title {
            font-size: 1.375rem;
            font-weight: 600;
            letter-spacing: -0.01em;
            color: #111827;
            margin: 0;
            line-height: 1.35;
        }
        .status-divider {
            width: 48px;
            height: 2px;
            background-color: #e5e7eb;
            margin: 1.5rem auto;
            border-radius: 2px;
        }
        .status-message {
            font-size: 0.95rem;
            color: #4b5563;
            margin: 0 0 2.25rem 0;
            line-height: 1.65;
        }
        .btn-refresh {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            background-color: #ffffff;
            color: #374151;
            padding: 0.75rem 1.75rem;
            border-radius: 6px;
            font-family: inherit;
            font-weight: 500;
            font-size: 0.875rem;
            border: 1px solid #d1d5db;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-refresh:hover {
            background-color: #f9fafb;
            border-color: #0d7c66;
            color: #0d7c66;
        }
        .btn-refresh:focus-visible {
            outline: 2px solid #0d7c66;
            outline-offset: 2px;
        }
        .btn-refresh svg {
            width: 1.125rem;
            height: 1.125rem;
        }
        @media (max-width: 480px) {
            .status-wrapper {
                padding: 2.5rem 1.5rem;
            }
        }
    </style>
</head>
<body>
    <main class="status-wrapper">
        <img src="{{ asset('default.png') }}" alt="System Logo" class="logo">

        <div class="status-icon-wrap" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" class="status-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                <path stroke-linecap="round" stroke-linejoin="round" d="M14.25 9v6m-4.5 0V9M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
        </div>

        <h1 class="status-title">Service Temporarily Interrupted</h1>
        <div class="status-divider"></div>
        <p class="status-message">
            Access has been paused. This may be due to an overdue invoice or a related account issue. Please contact system administration to restore service.
        </p>

        <button type="button" class="btn-refresh" onclick="window.location.reload()">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
            </svg>
            Refresh Page
        </button>
    </main>
</body>
</html>
