const div = d3.select("body").append("div")
        .attr("class", "tooltip")         
        .style("opacity", 0);

    function hbarchart (mydivname, mymargin, data, getLabel, getValue, title = "Barchart") {
        const margin = mymargin;
        width = 600 - margin.left - margin.right,
        height = Math.max(data.length*20, 250) - margin.top - margin.bottom;

        const y = d3.scaleBand()
               .range([ 0, height])
               .padding(0.1);

        const x = d3.scaleLinear()
            .range([ 0, width]);
    
        const svg = d3.select("#"+mydivname).append("svg")
            .attr("id", "svg")
            .attr("width", width + margin.left + margin.right)
            .attr("height", height + margin.top + margin.bottom)
            .append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");
         data.forEach(d => d.value = +getValue(d));
            // Mise en relation du scale avec les données
            y.domain(data.map(d => getLabel(d)));
            x.domain([0, d3.max(data, d => d.value)]);

            // Ajout de l'axe X au SVG
            // Déplacement de l'axe horizontal et du futur texte (via la fonction translate) au bas du SVG
            // Selection des noeuds text, positionnement puis rotation
            svg.append("g")
                .attr("transform", "translate(0," + height + ")")
                .call(d3.axisBottom(x).tickSize(0))
                .selectAll("text")	
                    .style("text-anchor", "end")
                    .attr("dx", "-.8em")
                    .attr("dy", ".15em")
                    .attr("transform", "rotate(-65)");

            // Ajout de l'axe Y au SVG avec 6 éléments de légende en utilisant la fonction ticks (sinon D3JS en place autant qu'il peut).
            svg.append("g")
                .call(d3.axisLeft(y));

           // ajout des bar
            svg.selectAll(".bar")
                .data(data)
            .enter().append("rect")
                .attr("class", "bar")
                .attr("y", d => y(getLabel(d)))
                .attr("height", y.bandwidth())
                .attr("x", x(0))
                .attr("width", d => x(d.value))
                .attr("fill", "#8F1204" )
                .attr("fill-opacity","0.5")
                //.attr("stroke", "#8F1204")
                //.attr("stroke-linecap", "round")
                //.attr("stroke-width", y.bandwidth() / 3)
                .on('mouseenter', function (actual, i) {
                    d3.select(this).attr('opacity', 0.5)
                })
                .on('mouseleave', function (actual, i) {
                    d3.select(this).attr('opacity', 1)
                })
                .on("mouseover", function(event, d) {
                    div.transition()        
                        .duration(200)      
                        .style("opacity", .9);
                    const [x, y] = d3.pointer(event);
                    div.html(getLabel(d) + "<br>" + d.value)
                        .style("left", (event.pageX) + "px")     
                        .style("top", (event.pageY) + "px");
                })
                .on("mouseout", function(d) {
                    div.transition()
                        .duration(500)
                        .style("opacity", 0);
                });
            svg.selectAll(".txthint").append("g").data(data).enter()
                        .append("text")
                        .attr("class", "txthint")
                        .attr("x",  d => (x(0) + x(d.value) + 5))
                        .attr("y", d => (y(getLabel(d)) + y.bandwidth() - 2))
                        .attr("font-size", 0.9*y.bandwidth())
                        .text(d => d.value);
            // ajout du titre
            svg.append("text")
                .attr("x", (width / 2))             
                .attr("y", 0 - (margin.top / 2))
                .attr("text-anchor", "middle")  
                .style("font-size", "16px")
                .text(title);
             
    }
    
    function vbarchart (mydivname, mymargin, data, getLabel, getValue, title = "Barchart") {
        const margin = mymargin;
        width = Math.max(data.length*20, 400) - margin.left - margin.right,
        height = 400 - margin.top - margin.bottom;

        const x = d3.scaleBand()
               .range([ 0, width])
               .padding(0.1);

        const y = d3.scaleLinear()
            .range([ height, 0]);
    
        const svg = d3.select("#"+mydivname).append("svg")
            .attr("id", "svg")
            .attr("width", width + margin.left + margin.right)
            .attr("height", height + margin.top + margin.bottom)
            .append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");
         data.forEach(d => d.value = +getValue(d));
            // Mise en relation du scale avec les données
            x.domain(data.map(d => getLabel(d)));
            y.domain([0, d3.max(data, d => d.value)]);

            // Ajout de l'axe X au SVG
            // Déplacement de l'axe horizontal et du futur texte (via la fonction translate) au bas du SVG
            // Selection des noeuds text, positionnement puis rotation
            svg.append("g")
                .attr("transform", "translate(0," + height + ")")
                .call(d3.axisBottom(x).tickSize(0))
                .selectAll("text")	
                    .style("text-anchor", "end")
                    .attr("dx", "-.8em")
                    .attr("dy", ".15em")
                    .attr("transform", "rotate(-65)");

            // Ajout de l'axe Y au SVG avec 6 éléments de légende en utilisant la fonction ticks (sinon D3JS en place autant qu'il peut).
            svg.append("g")
                .call(d3.axisLeft(y).ticks(6));

           // ajout des bar
            svg.selectAll(".bar")
                .data(data)
            .enter().append("rect")
                .attr("class", "bar")
                .attr("x", d => x(getLabel(d)))
                .attr("width", x.bandwidth())
                .attr("y", d => y(d.value))
                .attr("height", d => height - y(d.value))
                .attr("fill", "#8F1204" )
                .attr("fill-opacity","0.5")
                //.attr("stroke", "#8F1204")
                //.attr("stroke-linecap", "round")
                //.attr("stroke-width", y.bandwidth() / 3)
                .on('mouseenter', function (actual, i) {
                    d3.select(this).attr('opacity', 0.5)
                })
                .on('mouseleave', function (actual, i) {
                    d3.select(this).attr('opacity', 1)
                })
                .on("mouseover", function(event, d) {
                    div.transition()        
                        .duration(200)      
                        .style("opacity", .9);
                    const [x, y] = d3.pointer(event);
                    div.html(getLabel(d) + "<br>" + d.value)
                        .style("left", (event.pageX) + "px")     
                        .style("top", (event.pageY) + "px");
                })
                .on("mouseout", function(d) {
                    div.transition()
                        .duration(500)
                        .style("opacity", 0);
                });
            svg.selectAll(".txthint").append("g").data(data).enter()
                        .append("text")
                        .attr("class", "txthint")
                        .attr("y",  d =>  y(d.value) - 5)
                        .attr("x", d => x(getLabel(d)) + x.bandwidth()/ 3.0)
                        .attr("font-size", Math.min(0.9*x.bandwidth(),12))
                        .text(d => d.value);
            // ajout du titre
            svg.append("text")
                .attr("x", (width / 2))             
                .attr("y", 0 - (margin.top / 2))
                .attr("text-anchor", "middle")  
                .style("font-size", "16px")
                .text(title);
             
    }

    function groupedVbarchart(mydivname, mymargin, data, getLabel, series, title = "Barchart", options = {}) {
        const containerNode = document.getElementById(mydivname);
        if (!containerNode) {
            return;
        }
        const container = d3.select(containerNode);
        container.selectAll("*").remove();

        if (!Array.isArray(data) || data.length === 0) {
            container.append("p")
                .attr("class", "bdo-chart-empty")
                .text(options.emptyMessage || "Aucune donnée à afficher.");
            return;
        }

        const margin = Object.assign({top: 64, right: 20, bottom: 56, left: 56}, mymargin || {});
        const totalHeight = options.height || 320;
        const slotWidth = options.slotWidth || (series.length > 1 ? 56 : 44);
        const availableWidth = containerNode.clientWidth || 600;
        const totalWidth = Math.max(availableWidth, data.length * slotWidth + margin.left + margin.right, 340);
        const width = Math.max(120, totalWidth - margin.left - margin.right);
        const height = Math.max(120, totalHeight - margin.top - margin.bottom);

        const formatBarValue = typeof options.formatValue === "function"
            ? options.formatValue
            : (v => String(v));
        const formatTooltipValue = typeof options.formatTooltipValue === "function"
            ? options.formatTooltipValue
            : formatBarValue;
        const formatAxisValue = typeof options.formatAxisValue === "function"
            ? options.formatAxisValue
            : null;
        const activeLabel = options.activeLabel != null ? String(options.activeLabel) : null;
        const onBarClick = typeof options.onBarClick === "function" ? options.onBarClick : null;

        const x = d3.scaleBand().range([0, width]).padding(0.22);
        const xSeries = d3.scaleBand().padding(0.12);
        const y = d3.scaleLinear().range([height, 0]);

        const svgEl = container.append("svg")
            .attr("class", "bdo-chart-svg")
            .attr("width", totalWidth)
            .attr("height", totalHeight)
            .attr("role", "img")
            .attr("aria-label", title);

        const svg = svgEl.append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");

        x.domain(data.map(d => String(getLabel(d))));
        xSeries.domain(series.map(s => s.key)).range([0, x.bandwidth()]);
        const maxValue = d3.max(data, d => d3.max(series, s => Number(d[s.key]) || 0)) || 0;
        y.domain([0, maxValue === 0 ? 1 : maxValue * 1.12]).nice();

        // Grille horizontale discrète
        svg.append("g")
            .attr("class", "bdo-chart-grid")
            .call(d3.axisLeft(y).ticks(5).tickSize(-width).tickFormat(""))
            .call(g => g.select(".domain").remove());

        // Axe X
        const rotateLabels = x.bandwidth() < 46;
        const xAxisGroup = svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-x")
            .attr("transform", "translate(0," + height + ")")
            .call(d3.axisBottom(x).tickSizeOuter(0));
        if (rotateLabels) {
            xAxisGroup.selectAll("text")
                .style("text-anchor", "end")
                .attr("dx", "-.6em")
                .attr("dy", ".15em")
                .attr("transform", "rotate(-40)");
        }
        if (activeLabel !== null) {
            xAxisGroup.selectAll("text")
                .filter(d => String(d) === activeLabel)
                .style("font-weight", "700")
                .style("fill", "#8F1204");
        }

        // Axe Y
        const yAxis = d3.axisLeft(y).ticks(5);
        if (formatAxisValue) {
            yAxis.tickFormat(formatAxisValue);
        }
        svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-y")
            .call(yAxis)
            .call(g => g.select(".domain").remove());

        const groups = svg.selectAll(".bar-group")
            .data(data)
            .enter().append("g")
            .attr("class", "bar-group")
            .attr("transform", d => "translate(" + x(String(getLabel(d))) + ",0)");

        // Fond discret pour la colonne sélectionnée
        if (activeLabel !== null) {
            groups.filter(d => String(getLabel(d)) === activeLabel)
                .append("rect")
                .attr("class", "bdo-chart-active-bg")
                .attr("x", -3)
                .attr("y", 0)
                .attr("width", x.bandwidth() + 6)
                .attr("height", height)
                .attr("rx", 4);
        }

        const positionTooltip = function(event) {
            const node = div.node();
            const tipWidth = node ? node.offsetWidth : 140;
            const maxLeft = Math.max(8, window.scrollX + document.documentElement.clientWidth - tipWidth - 12);
            const left = Math.min(event.pageX + 12, maxLeft);
            const top = Math.max(8, event.pageY - 38);
            div.style("left", left + "px").style("top", top + "px");
        };

        const bars = groups.selectAll("rect.bdo-chart-bar")
            .data(d => series.map(s => ({
                key: s.key,
                label: s.label,
                color: s.color,
                value: Number(d[s.key]) || 0,
                category: String(getLabel(d)),
                datum: d
            })))
            .enter().append("rect")
            .attr("class", "bdo-chart-bar")
            .attr("x", d => xSeries(d.key))
            .attr("width", Math.max(4, xSeries.bandwidth()))
            .attr("y", d => y(d.value))
            .attr("height", d => Math.max(0, height - y(d.value)))
            .attr("rx", 3)
            .attr("fill", d => d.color)
            .attr("fill-opacity", 0.85)
            .on("mouseover", function(event, d) {
                d3.select(this).attr("fill-opacity", 1);
                div.text("");
                div.append("strong").text(d.category);
                div.append("br");
                div.append("span").text(d.label + " : " + formatTooltipValue(d.value));
                div.transition().duration(120).style("opacity", 0.96);
                positionTooltip(event);
            })
            .on("mousemove", function(event) {
                positionTooltip(event);
            })
            .on("mouseout", function() {
                d3.select(this).attr("fill-opacity", 0.85);
                div.transition().duration(200).style("opacity", 0);
            });

        if (onBarClick) {
            bars.style("cursor", "pointer").on("click", function(event, d) {
                div.style("opacity", 0);
                onBarClick(d.datum);
            });
        }

        if (xSeries.bandwidth() >= 18) {
            groups.selectAll(".bar-value")
                .data(d => series.map(s => ({
                    key: s.key,
                    value: Number(d[s.key]) || 0
                })))
                .enter().append("text")
                .filter(d => d.value > 0)
                .attr("class", "bar-value")
                .attr("x", d => xSeries(d.key) + xSeries.bandwidth() / 2)
                .attr("y", d => y(d.value) - 5)
                .attr("text-anchor", "middle")
                .attr("font-size", 10)
                .text(d => formatBarValue(d.value));
        }

        // Titre
        svg.append("text")
            .attr("class", "bdo-chart-title")
            .attr("x", 0)
            .attr("y", -margin.top + 20)
            .text(title);

        // Légende alignée sous le titre
        const legend = svg.append("g")
            .attr("class", "bdo-chart-legend")
            .attr("transform", "translate(0," + (-margin.top + 42) + ")");
        let legendOffset = 0;
        series.forEach(s => {
            const item = legend.append("g").attr("transform", "translate(" + legendOffset + ",0)");
            item.append("rect")
                .attr("width", 11)
                .attr("height", 11)
                .attr("y", -9)
                .attr("rx", 2)
                .attr("fill", s.color);
            item.append("text")
                .attr("x", 16)
                .attr("y", 0)
                .attr("font-size", 11)
                .text(s.label);
            legendOffset += Math.max(90, s.label.length * 8 + 34);
        });
    }