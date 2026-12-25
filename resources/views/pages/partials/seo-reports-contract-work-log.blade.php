<div class="table-responsive">
    <table class="cabinet-sr-data-table cabinet-sr-work-log">
        <thead>
        <tr>
            <th>№</th>
            <th>{{ __('SEO report work log task') }}</th>
            <th>{{ __('SEO report work log date') }}</th>
            <th>{{ __('Status') }}</th>
            <th>{{ __('SEO report work log assignee') }}</th>
            <th>{{ __('SEO report work log specialist comment') }}</th>
            <th>{{ __('SEO report work log needs approval') }}</th>
            <th>{{ __('SEO report work log client comment') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach($rows as $row)
            <tr>
                <td>{{ $row['n'] ?? '' }}</td>
                <td>{{ $row['title'] ?? '' }}</td>
                <td class="text-nowrap">{{ !empty($row['date']) ? \Carbon\Carbon::parse($row['date'])->format('d.m.Y') : '—' }}</td>
                <td>{{ $row['status_label'] ?? '' }}</td>
                <td>{{ $row['assignee'] ?? '—' }}</td>
                <td>{!! !empty($row['specialist_comment']) ? nl2br(e($row['specialist_comment'])) : '—' !!}</td>
                <td>{{ !empty($row['needs_client_approval']) ? __('Yes') : __('No') }}</td>
                <td>{!! !empty($row['client_comment']) ? nl2br(e($row['client_comment'])) : '—' !!}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
