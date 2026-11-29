@props(['month' => null, 'selectedStatus' => null])

<button type="button" @class(['nav-disclosure', 'active' => $selectedStatus !== null]) id="schedule-nav-toggle" aria-controls="schedule-nav-filters" aria-expanded="true">
    <span class="material-symbols-rounded" aria-hidden="true">calendar_month</span>Roasting schedule
    <i class="nav-chevron" aria-hidden="true"></i>
</button>
<div class="nav-filters" id="schedule-nav-filters" role="group" aria-label="Roasting schedule status">
    @foreach (['all' => 'All scheduled', 'pending' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed'] as $status => $label)
        <a href="{{ route('admin.schedule', ['month' => $month, 'status' => $status === 'all' ? null : $status]) }}"
           @if ($status === $selectedStatus) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</div>
<script>
    (() => {
        const toggle = document.getElementById('schedule-nav-toggle');
        const filters = document.getElementById('schedule-nav-filters');
        const setExpanded = (expanded) => {
            toggle.setAttribute('aria-expanded', String(expanded));
            filters.hidden = !expanded;
        };
        setExpanded(toggle.classList.contains('active'));
        toggle.addEventListener('click', () => setExpanded(filters.hidden));
    })();
</script>
