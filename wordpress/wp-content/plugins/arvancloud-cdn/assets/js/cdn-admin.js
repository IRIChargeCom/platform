//JS code goes here

(function( $ ) {
	'use strict';

  $(document).ready(function() {

    // Accordion script
    $('.ar-accordion__toggle').on('click', function() {
      const $this = $(this);
      const $accordion = $this.parents('.ar-accordion');
      const $accordion_content = $accordion.find('.ar-accordion__content');

      if($accordion.hasClass('active')) {
        $accordion_content.css('maxHeight', '');

      } else {
        $accordion_content.css('maxHeight', $accordion_content.prop('scrollHeight') + 'px');
      }

      $this.toggleClass('active');
      $accordion.toggleClass('active');
    });

    $('.ar-modal-toggle').on('click', function() {
      const target_modal = $(this).data('modal');
      $(`#${target_modal}`).addClass('active');
      $('.ar-wrap').append('<div class="ar-modal-backdrop"></div>');
    });

    $('.ar-modal [data-action="close"]').on('click', function() {
      $(this).parents('.ar-modal').removeClass('active');
      $('.ar-wrap .ar-modal-backdrop').remove();
    });

    // Charts
    
    new Chart(document.getElementById('traffic-saved'), {
      type: 'doughnut',
      data: {
        datasets: [
          {
            data: [1, 2, 3],
            backgroundColor: ['#00BABA', '#EE5353', '#EDA232'],
          },
        ]
      },
      options: {
        plugins: {
          tooltip: {
            enabled: false,
          }
        },
        cutout: '35%',
      }
    });

    new Chart(document.getElementById('request-saved'), {
      type: 'doughnut',
      data: {
        datasets: [
          {
            data: [5, 2, 3],
            backgroundColor: ['#00BABA', '#EE5353', '#EDA232'],
          },
        ]
      },
      options: {
        plugins: {
          tooltip: {
            enabled: false,
          }
        },
        cutout: '35%',
      }
    });

    const traffic_analysis = document.getElementById('traffic-analysis');

    const gradient_red = traffic_analysis.getContext("2d").createLinearGradient(0, 0, 0, 521);
    gradient_red.addColorStop(0, 'rgba(252, 87, 87, 1)');   
    gradient_red.addColorStop(1, 'rgba(252, 87, 87, 0)');

    const gradient_orange = traffic_analysis.getContext("2d").createLinearGradient(0, 0, 0, 521);
    gradient_orange.addColorStop(0, 'rgba(249, 165, 64, 1)');   
    gradient_orange.addColorStop(1, 'rgba(249, 165, 64, 0)');

    const gradient_green = traffic_analysis.getContext("2d").createLinearGradient(0, 0, 0, 521);
    gradient_green.addColorStop(0, 'rgba(0, 186, 186, 1)');   
    gradient_green.addColorStop(1, 'rgba(0, 186, 186, 0)');

    const data = {
      labels: ['1', '2', '3', '4'],
      datasets: [
        {
          label: 'Total',
          data: [1, 3, 6, 3],
          borderColor: '#EE5353',
          backgroundColor: gradient_red,
          fill: true
        },
        {
          label: 'Saved',
          data: [2, 3, 4, 6],
          borderColor: '#00BABA',
          backgroundColor: gradient_green,
          fill: true
        },
        {
          label: 'Baypass',
          data: [1, 4, 8, 2],
          borderColor: '#EDA232',
          backgroundColor: gradient_orange,
          fill: true
        },
      ]
    };

    new Chart(traffic_analysis, {
      type: 'line',
      data: data,
      options: {
        plugins: {
          legend: {
            position: 'bottom',
            reverse: true,
            labels: {
              usePointStyle: true,
              padding: 24,
              color: '#465a71',
            },
          },
          tooltip: {
            displayColors: false,
            borderColor: '#00baba',
            backgroundColor: '#fff',
            bodyColor: '#253343',
            borderWidth: 1,
            usePointStyle: true,
            cornerRadius: 12,
            caretSize: 12,
            padding: 8,
            titleMarginBottom: 0,
            titleSpacing: 0,
            titleColor: '#253343',
          },
        },
        interaction: {
          mode: 'index',
          axis: 'x',
          intersect: false
        },
        scales: {
          y: {
            ticks: {
              display: false,
            }
          },
          x: {
            grid: {
              display: false,
            }
          }
        }
      },
      plugins: [{
        afterDraw: chart => {
          if (chart.tooltip?._active?.length) {
            let x = chart.tooltip._active[0].element.x;
            let yAxis = chart.scales.y;
            let ctx = chart.ctx;
            ctx.save();
            ctx.beginPath();
            ctx.moveTo(x, yAxis.top);
            ctx.lineTo(x, yAxis.bottom);
            ctx.lineWidth = 1;
            ctx.strokeStyle = '#00baba';
            ctx.stroke();
            ctx.restore();
          }
        }
      }],
    });

    const users_analysis = document.getElementById('users-analysis');

    new Chart(users_analysis, {
      type: 'line',
      data: {
        labels: ['1', '2', '3', '4', '5', '6', '7', '8'],
        datasets: [
          {
            label: 'کاربران',
            data: [1, 3, 6, 3, 4, 2, 5, 6],
            borderColor: '#eda232',
            backgroundColor: gradient_orange,
            fill: true
          },
        ]
      },
      options: {
        plugins: {
          legend: {
            position: 'bottom',
            labels: {
              usePointStyle: true,
              padding: 24,
              color: '#465a71',
            },
          },
          tooltip: {
            displayColors: false,
            borderColor: '#eda232',
            backgroundColor: '#fff',
            bodyColor: '#253343',
            borderWidth: 1,
            usePointStyle: true,
            cornerRadius: 12,
            caretSize: 12,
            padding: 8,
            titleMarginBottom: 0,
            titleSpacing: 0,
            titleColor: '#253343',
          },
        },
        interaction: {
          mode: 'index',
          axis: 'x',
          intersect: false
        },
        scales: {
          y: {
            ticks: {
              display: false,
            }
          },
          x: {
            grid: {
              display: false,
            }
          }
        }
      },
      plugins: [{
        afterDraw: chart => {
          if (chart.tooltip?._active?.length) {
            let x = chart.tooltip._active[0].element.x;
            let yAxis = chart.scales.y;
            let ctx = chart.ctx;
            ctx.save();
            ctx.beginPath();
            ctx.moveTo(x, yAxis.top);
            ctx.lineTo(x, yAxis.bottom);
            ctx.lineWidth = 1;
            ctx.strokeStyle = '#eda232';
            ctx.stroke();
            ctx.restore();
          }
        }
      }],
    });

    fetch('https://unpkg.com/world-atlas/countries-50m.json').then((r) => r.json()).then((data) => {
      const countries = ChartGeo.topojson.feature(data, data.objects.countries).features;

      new Chart(document.getElementById("geo").getContext("2d"), {
        type: 'choropleth',
        data: {
          labels: countries.map((d) => d.properties.name),
          datasets: [{
            label: 'Countries',
            data: countries.map((d) => ({feature: d, value: Math.random()})),
          }]
        },
        options: {
          showOutline: false,
          showGraticule: false,
          plugins: {
            legend: {
              display: false
            },
            tooltip: {
              displayColors: false,
              borderColor: '#00baba',
              backgroundColor: '#fff',
              bodyColor: '#253343',
              borderWidth: 1,
              usePointStyle: true,
              cornerRadius: 12,
              caretSize: 12,
              padding: 8,
              titleMarginBottom: 0,
              titleSpacing: 0,
              titleColor: '#253343',
              xAlign: 'center',
              yAlign: 'bottom',
            }
          },
          scales: {
            projection: {
              axis: 'x',
              projection: 'equalEarth'
            },
            color: {
              interpolate: (v) => {
                if (v < 0.1) {
                  return "#E9EDF5";
                } else if (v < 0.2) {
                  return "#E6F8F8";
                } else if (v < 0.3) {
                  return "#BFEEEE";
                } else if (v < 0.4) {
                  return "#99E3E3";
                } else if (v < 0.5) {
                  return "#40CDCD";
                } else if (v < 0.6) {
                  return "#00BABA";
                } else if (v < 0.7) {
                  return "#00A7A7";
                } else if (v < 0.8) {
                  return "#008C8C";
                } else if (v < 0.9) {
                  return "#007070";
                } else {
                  return "#005B5B";
                }
              },
            } 
          }
        }
      });
    });

  });

})( jQuery );
  