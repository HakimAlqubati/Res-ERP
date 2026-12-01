<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Employee Branch Transfers Report</title>
    <style>
        :root {
            --bg: #f8fafc;
            --surface: #ffffff;
            --border: #e2e8f0;
            --text: #0f172a;
            --muted: #64748b;
            --accent: #2563eb;
            --from-bg: #fef2f2;
            --from-fg: #b91c1c;
            --to-bg: #ecfdf5;
            --to-fg: #047857;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
        }
        .container {
            max-width: 1100px;
            margin: 32px auto;
            padding: 0 16px;
        }
        .header {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 16px;
        }
        .header h1 {
            margin: 0;
            font-size: 22px;
            font-weight: 700;
        }
        .meta {
            font-size: 13px;
            color: var(--muted);
        }
        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
        }
        .table-wrap {
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }
        th, td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            white-space: nowrap;
        }
        th {
            background: #f1f5f9;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--muted);
        }
        tbody tr:last-child td {
            border-bottom: 0;
        }
        tbody tr:hover {
            background: #f8fafc;
        }
        .emp-no {
            color: var(--muted);
            font-size: 12px;
            margin-left: 6px;
        }
        .badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 9999px;
            font-size: 12px;
            font-weight: 600;
        }
        .badge-from {
            background: var(--from-bg);
            color: var(--from-fg);
        }
        .badge-to {
            background: var(--to-bg);
            color: var(--to-fg);
        }
        .empty {
            padding: 40px 16px;
            text-align: center;
            color: var(--muted);
            font-size: 14px;
        }
        .pagination-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 16px;
            border-top: 1px solid var(--border);
            background: #f8fafc;
            font-size: 13px;
        }
        .pagination-links {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 4px;
        }
        .page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 32px;
            height: 32px;
            padding: 0 10px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--surface);
            color: var(--text);
            text-decoration: none;
            font-weight: 500;
        }
        .page-link:hover {
            border-color: var(--accent);
            color: var(--accent);
        }
        .page-link.active {
            background: var(--accent);
            border-color: var(--accent);
            color: #ffffff;
        }
        .page-link.disabled {
            color: #cbd5e1;
            pointer-events: none;
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>Latest Employee Branch Transfers</h1>
        <div class="meta">Total transfers: {{ number_format($transfers->total()) }}</div>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>#</th>
                    <th>Employee</th>
                    <th>From Branch</th>
                    <th>To Branch</th>
                    <th>Transfer Date</th>
                </tr>
                </thead>
                <tbody>
                @forelse($transfers as $index => $transfer)
                    <tr>
                        <td>{{ $transfers->firstItem() + $index }}</td>
                        <td>
                            <strong>{{ $transfer->employee_name }}</strong>
                            @if($transfer->employee_no)
                                <span class="emp-no">#{{ $transfer->employee_no }}</span>
                            @endif
                        </td>
                        <td><span class="badge badge-from">{{ $transfer->from_branch_name }}</span></td>
                        <td><span class="badge badge-to">{{ $transfer->to_branch_name }}</span></td>
                        <td>{{ substr((string) $transfer->transfer_date, 0, 10) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty">No branch transfers found.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @if($transfers->hasPages())
            @php
                $current = $transfers->currentPage();
                $last = $transfers->lastPage();
                $start = max(1, $current - 2);
                $end = min($last, $current + 2);
            @endphp
            <div class="pagination-bar">
                <div class="meta">
                    Showing {{ $transfers->firstItem() }} to {{ $transfers->lastItem() }} of {{ number_format($transfers->total()) }} results
                </div>
                <div class="pagination-links">
                    <a class="page-link {{ $transfers->onFirstPage() ? 'disabled' : '' }}"
                       href="{{ $transfers->previousPageUrl() ?? '#' }}">Previous</a>

                    @if($start > 1)
                        <a class="page-link" href="{{ $transfers->url(1) }}">1</a>
                        @if($start > 2)
                            <span class="meta" style="padding: 0 4px;">...</span>
                        @endif
                    @endif

                    @for($page = $start; $page <= $end; $page++)
                        <a class="page-link {{ $page === $current ? 'active' : '' }}"
                           href="{{ $transfers->url($page) }}">{{ $page }}</a>
                    @endfor

                    @if($end < $last)
                        @if($end < $last - 1)
                            <span class="meta" style="padding: 0 4px;">...</span>
                        @endif
                        <a class="page-link" href="{{ $transfers->url($last) }}">{{ $last }}</a>
                    @endif

                    <a class="page-link {{ !$transfers->hasMorePages() ? 'disabled' : '' }}"
                       href="{{ $transfers->nextPageUrl() ?? '#' }}">Next</a>
                </div>
            </div>
        @endif
    </div>
</div>
</body>
</html>
