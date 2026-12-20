<div class="alert alert-info mb-6">
    <x-icon name="o-information-circle" class="w-5 h-5" />
    <div class="space-y-2">
        <p>
            فرمت‌های پشتیبانی‌شده: <strong>.xlsx، .xls، .csv</strong> (حداکثر ۱۰ مگابایت).
            ستون الزامی <code class="px-1 bg-base-200 rounded">full_path</code> (مسیر کامل) و
            <code class="px-1 bg-base-200 rounded">unit_type</code> (نوع واحد) است.
            شناسه واحد بر اساس <strong>مسیر کامل</strong> تطبیق داده می‌شود؛ ردیفی با مسیر موجود
            به‌روزرسانی و ردیف تازه ایجاد می‌شود.
        </p>
        <p>
            فایل خروجی اکسل واحدها هم بدون تغییر قابل ورود است (عنوان‌های فارسی شناسایی می‌شوند و
            ستون «شناسه» نادیده گرفته می‌شود). ستون‌های پشتیبانی‌شده:
            <code class="px-1 bg-base-200 rounded">full_path</code>،
            <code class="px-1 bg-base-200 rounded">name</code>،
            <code class="px-1 bg-base-200 rounded">unit_type</code>،
            <code class="px-1 bg-base-200 rounded">province</code>،
            <code class="px-1 bg-base-200 rounded">county</code>،
            <code class="px-1 bg-base-200 rounded">parent_name</code>،
            <code class="px-1 bg-base-200 rounded">depth</code>،
            <code class="px-1 bg-base-200 rounded">status</code>،
            <code class="px-1 bg-base-200 rounded">is_active</code>،
            @if(\App\Support\Features::ticketsEnabled())
            <code class="px-1 bg-base-200 rounded">can_receive_tickets</code>،
            @endif
            <code class="px-1 bg-base-200 rounded">description</code>،
            <code class="px-1 bg-base-200 rounded">lat</code>،
            <code class="px-1 bg-base-200 rounded">lng</code>.
            هر ستون ناشناخته کل شیت را در پیش‌نمایش رد می‌کند.
        </p>
    </div>
</div>
