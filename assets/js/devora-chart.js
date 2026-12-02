class DevoraChart {
  constructor(elementId, data, options = {}) {
    this.container = document.getElementById(elementId);
    if (!this.container) return;

    if (this.container.tagName === "CANVAS") {
      const div = document.createElement("div");
      div.id = elementId;
      div.className = "devora-custom-chart";
      this.container.parentNode.replaceChild(div, this.container);
      this.container = div;
    }

    this.data = data;
    this.options = options;
    this.render();

    window.addEventListener("resize", () => this.render());
  }

  render() {
    const labels = this.data.labels || [];
    const datasets = this.data.datasets || [];
    if (labels.length === 0 || datasets.length === 0) {
      this.container.innerHTML =
        '<p style="text-align:center; color:#999;">داده‌ای برای نمایش وجود ندارد</p>';
      return;
    }

    // محاسبه بیشترین مقدار در تمام دیتاست‌ها برای تنظیم محور Y
    let maxVal = 1;
    datasets.forEach((ds) => {
      const dsMax = Math.max(...(ds.data || []), 1);
      if (dsMax > maxVal) maxVal = dsMax;
    });

    const type = this.options.type || "line";
    const width = this.container.clientWidth || 800;
    const height = this.options.height || 250;
    const paddingX = 40;
    const paddingY = 30;
    const plotHeight = height - 2 * paddingY;
    const plotWidth = width - 2 * paddingX;
    const numDatasets = datasets.length;

    let svg = `<svg width="100%" height="${height}" viewBox="0 0 ${width} ${height}" xmlns="http://www.w3.org/2000/svg">`;

    // رسم خطوط شبکه و مقادیر محور Y
    for (let i = 0; i <= 4; i++) {
      let gridY = paddingY + i * (plotHeight / 4);
      let valLabel = Math.round(maxVal - i * (maxVal / 4));
      svg += `<line x1="${paddingX}" y1="${gridY}" x2="${width - paddingX}" y2="${gridY}" stroke="#eaeaea" stroke-width="1" />`;
      svg += `<text x="${paddingX - 10}" y="${gridY}" font-size="11" text-anchor="end" alignment-baseline="middle" fill="#888">${valLabel}</text>`;
    }

    // محورهای اصلی X و Y
    svg += `<line x1="${paddingX}" y1="${height - paddingY}" x2="${width - paddingX}" y2="${height - paddingY}" stroke="#ccc" stroke-width="1" />`;
    svg += `<line x1="${paddingX}" y1="${paddingY}" x2="${paddingX}" y2="${height - paddingY}" stroke="#ccc" stroke-width="1" />`;

    // رسم راهنما (Legend)
    let legendX = paddingX + 20;
    datasets.forEach((ds, i) => {
      const color = ds.color || (i === 0 ? "#0073aa" : "#d63638");
      const label = ds.label || `دیتاست ${i + 1}`;

      // رسم مربع رنگی در سمت راست
      svg += `<rect x="${legendX + 70}" y="10" width="12" height="12" fill="${color}" rx="2" />`;

      // رسم متن در سمت چپ مربع رنگی
      // در محیط RTL، text-anchor="start" از نقطه مشخص شده به سمت چپ کشیده می‌شود
      svg += `<text x="${legendX + 60}" y="16" font-size="12" text-anchor="start" dominant-baseline="middle" alignment-baseline="middle" fill="#555">${label}</text>`;

      // افزایش فاصله بین آیتم‌های راهنما
      legendX += 110;
    });

    // رسم نمودار
    const stepX =
      plotWidth /
      (type === "bar"
        ? labels.length
        : labels.length > 1
          ? labels.length - 1
          : 1);

    if (type === "bar") {
      const totalBarWidth = Math.min(stepX * 0.8, 60);
      const singleBarWidth = totalBarWidth / numDatasets;

      for (let i = 0; i < labels.length; i++) {
        let centerX = paddingX + (i + 0.5) * stepX;

        datasets.forEach((ds, dsIndex) => {
          let val = ds.data && ds.data[i] ? ds.data[i] : 0;
          let color = ds.color || (dsIndex === 0 ? "#0073aa" : "#d63638");
          let rectH = (val / maxVal) * plotHeight;

          let xOffset = (dsIndex - (numDatasets - 1) / 2) * singleBarWidth;
          let x = centerX + xOffset - singleBarWidth / 2;
          let y = height - paddingY - rectH;

          svg += `<rect x="${x}" y="${y}" width="${singleBarWidth * 0.9}" height="${rectH}" fill="${color}" style="cursor:pointer;">
                    <title>${ds.label || ""} - ${labels[i]}: ${val}</title>
                  </rect>`;
        });

        if (labels.length <= 15 || i % Math.ceil(labels.length / 10) === 0) {
          svg += `<text x="${centerX}" y="${height - paddingY + 15}" font-size="10" text-anchor="middle" fill="#666">${labels[i]}</text>`;
        }
      }
    } else {
      datasets.forEach((ds, dsIndex) => {
        let points = [];
        let color = ds.color || (dsIndex === 0 ? "#0073aa" : "#d63638");

        for (let i = 0; i < (ds.data || []).length; i++) {
          let val = ds.data[i] || 0;
          let x = paddingX + i * stepX;
          let y = height - paddingY - (val / maxVal) * plotHeight;
          points.push(`${x},${y}`);
        }

        svg += `<polyline points="${points.join(" ")}" fill="none" stroke="${color}" stroke-width="2" />`;

        for (let i = 0; i < (ds.data || []).length; i++) {
          let val = ds.data[i] || 0;
          let x = paddingX + i * stepX;
          let y = height - paddingY - (val / maxVal) * plotHeight;

          svg += `<circle cx="${x}" cy="${y}" r="4" fill="${color}" style="cursor:pointer;">
                    <title>${ds.label || ""} - ${labels[i]}: ${val}</title>
                  </circle>`;

          if (
            dsIndex === 0 &&
            (labels.length <= 15 || i % Math.ceil(labels.length / 10) === 0)
          ) {
            svg += `<text x="${x}" y="${height - paddingY + 15}" font-size="10" text-anchor="middle" fill="#666">${labels[i]}</text>`;
          }
        }
      });
    }

    svg += `</svg>`;
    this.container.innerHTML = svg;
  }
}
