(function ($) {
  "use strict";

  let downloadsChart = null;

  function loadCharts(range) {
    $.get(
      devoraDashboard.ajax,
      {
        action: "devora_dashboard_chart",
        nonce: devoraDashboard.nonce,
        range: range,
      },
      function (data) {
        if (!data || data.length === 0) {
          $("#downloads_chart").html(
            '<p style="text-align:center; color:#999; margin-top:50px;">داده‌ای یافت نشد</p>',
          );
          return;
        }

        const labels = data.map((d) => d.label);
        const downloads = data.map((d) => parseInt(d.downloads || 0));
        const streams = data.map((d) => parseInt(d.streams || 0));

        // استفاده از کلاس DevoraChart با دو دیتاست
        new DevoraChart(
          "downloads_chart",
          {
            labels: labels,
            datasets: [
              {
                label: "دانلودها",
                data: downloads,
                color: "#0073aa", // آبی
              },
              {
                label: "استریم‌ها",
                data: streams,
                color: "#d63638", // قرمز
              },
            ],
          },
          {
            // برای نمایش روزانه از نمودار خطی و برای هفتگی/ماهانه از نمودار میله‌ای استفاده می‌کنیم (اختیاری)
            type: range === "daily" ? "line" : "bar",
            height: 250,
          },
        );
      },
    );
  }

  function loadTopUsers() {
    $.get(
      devoraDashboard.ajax,
      {
        action: "devora_dashboard_top_users",
        nonce: devoraDashboard.nonce,
      },
      function (res) {
        const tbody = $("#devora-top-users tbody");
        tbody.empty();

        // Check for res.success and res.data instead of just data
        if (!res.success || !res.data || res.data.length === 0) {
          tbody.append('<tr><td colspan="3">داده‌ای یافت نشد</td></tr>');
          return;
        }

        res.data.forEach(function (user) {
          tbody.append(
            "<tr>" +
              "<td><a href='#' class='devora-view-user' data-uid='" +
              user.user_id +
              "' data-uname='" +
              user.display_name +
              "'>" +
              user.display_name +
              "</a></td>" +
              "<td>" +
              user.total_downloads +
              "</td>" +
              "<td>" +
              user.total_streams +
              "</td>" +
              "</tr>",
          );
        });
      },
    ).fail(function () {
      $("#devora-top-users tbody").html(
        '<tr><td colspan="3" style="color:red;">Error loading users.</td></tr>',
      );
    });
  }

  function loadTopServers() {
    $.get(
      devoraDashboard.ajax,
      {
        action: "devora_dashboard_top_servers",
        nonce: devoraDashboard.nonce,
      },
      function (data) {
        const tbody = $("#devora-top-servers tbody");
        tbody.empty();

        if (!data || data.length === 0) {
          tbody.append('<tr><td colspan="2">داده‌ای یافت نشد</td></tr>');
          return;
        }

        data.forEach(function (server) {
          tbody.append(
            "<tr>" +
              "<td>" +
              (server.server_name || "نامشخص") +
              "</td>" +
              "<td>" +
              server.formatted_bandwidth +
              "</td>" +
              "</tr>",
          );
        });
      },
    );
  }

  $(document).ready(function () {
    const rangeSelect = $("#devora-range");

    if (rangeSelect.length > 0) {
      loadCharts(rangeSelect.val());
      loadTopUsers();
      loadTopServers();

      rangeSelect.on("change", function () {
        loadCharts($(this).val());
      });
    }
  });

  // تابع مجزا برای دریافت و رندر فایل‌های کاربر همراه با صفحه‌بندی
  function loadUserFiles(uid, uname, page = 1) {
    $("#devora-user-files-table tbody").html(
      '<tr><td colspan="4">در حال بارگذاری...</td></tr>',
    );
    $("#devora-modal-pagination").empty();

    $.get(
      devoraDashboard.ajax,
      {
        action: "devora_get_user_downloads",
        nonce: devoraDashboard.nonce,
        user_id: uid,
        paged: page,
      },
      function (res) {
        const tbody = $("#devora-user-files-table tbody");
        tbody.empty();

        if (res.success && res.data.items && res.data.items.length > 0) {
          // رندر جدول
          res.data.items.forEach(function (file) {
            tbody.append(
              "<tr>" +
                "<td>" +
                file.type +
                "</td>" +
                "<td style='direction:ltr; text-align:right; word-break:break-all;'>" +
                file.file_url +
                "</td>" +
                "<td style='direction:ltr; text-align:right;'>" +
                file.date +
                "</td>" +
                "<td style='direction:ltr; text-align:right;'>" +
                file.size +
                "</td>" +
                "</tr>",
            );
          });

          // رندر دکمه‌های صفحه‌بندی (پنجره ۵ تایی + اولین/آخرین)
          const totalPages = parseInt(res.data.total_pages);
          const currentPage = parseInt(res.data.current_page);

          if (totalPages > 1) {
            let paginationHtml = "";
            const maxLinks = 5;
            let startPage = Math.max(1, currentPage - Math.floor(maxLinks / 2));
            let endPage = startPage + maxLinks - 1;

            if (endPage > totalPages) {
              endPage = totalPages;
              startPage = Math.max(1, endPage - maxLinks + 1);
            }

            // دکمه‌های "اولین" و "قبلی"
            if (currentPage > 1) {
              paginationHtml += `<button type="button" class="button load-modal-page" data-page="1" data-uid="${uid}" data-uname="${uname}">اولین</button> `;
              paginationHtml += `<button type="button" class="button load-modal-page" data-page="${currentPage - 1}" data-uid="${uid}" data-uname="${uname}">&laquo; قبلی</button> `;
            }

            // دکمه‌های شماره‌دار
            for (let i = startPage; i <= endPage; i++) {
              const activeClass = i === currentPage ? "button-primary" : "";
              paginationHtml += `<button type="button" class="button ${activeClass} load-modal-page" data-page="${i}" data-uid="${uid}" data-uname="${uname}">${i}</button> `;
            }

            // دکمه‌های "بعدی" و "آخرین"
            if (currentPage < totalPages) {
              paginationHtml += `<button type="button" class="button load-modal-page" data-page="${currentPage + 1}" data-uid="${uid}" data-uname="${uname}">بعدی &raquo;</button> `;
              paginationHtml += `<button type="button" class="button load-modal-page" data-page="${totalPages}" data-uid="${uid}" data-uname="${uname}">آخرین</button>`;
            }

            $("#devora-modal-pagination").html(paginationHtml);
          }
        } else {
          tbody.append(
            '<tr><td colspan="4">هیچ فایلی برای این کاربر یافت نشد.</td></tr>',
          );
        }
      },
    ).fail(function () {
      $("#devora-user-files-table tbody").html(
        '<tr><td colspan="4" style="color:red;">خطا در دریافت اطلاعات</td></tr>',
      );
    });
  }

  // کلیک روی نام کاربر برای باز کردن مودال
  $(document).on("click", ".devora-view-user", function (e) {
    e.preventDefault();
    const uid = $(this).data("uid");
    const uname = $(this).data("uname");

    $("#devora-modal-username").text(uname);
    $("#devora-user-modal-backdrop").fadeIn(200);
    $("#devora-user-modal").fadeIn(200);

    // فراخوانی صفحه اول
    loadUserFiles(uid, uname, 1);
  });

  // کلیک روی دکمه‌های صفحه‌بندی داخل مودال (Event Delegation)
  $(document).on("click", ".load-modal-page", function (e) {
    e.preventDefault();
    const page = $(this).data("page");
    const uid = $(this).data("uid");
    const uname = $(this).data("uname");

    // فراخوانی مجدد با شماره صفحه جدید
    loadUserFiles(uid, uname, page);
  });

  // بستن مودال
  $("#devora-close-modal, #devora-user-modal-backdrop").on(
    "click",
    function () {
      $("#devora-user-modal").fadeOut(200);
      $("#devora-user-modal-backdrop").fadeOut(200);
    },
  );
})(jQuery);
