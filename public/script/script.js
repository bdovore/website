function openPickup(myCategory, myText, myForm, myElement, isMandatory, myEditeur) {
    if ((isMandatory == true) && (myText.length < 2)) {
        alert('Veuillez saisir au moins 2 caractères');
        return;
    }
    if (myCategory == "collection" && myEditeur == '') {
        alert("Veuillez saisir l'éditeur en premier");
        return;
    }
    var params = "cat=" + encodeURIComponent(myCategory)
        + "&text=" + encodeURIComponent(myText)
        + "&ReturnDoc=" + encodeURIComponent(myForm)
        + "&ReturnElement=" + encodeURIComponent(myElement);
    if (myCategory == "collection") {
        params += "&IdEditeur=" + encodeURIComponent(myEditeur);
    }
    open("../admin/pickup?" + params, "myname", "scrollbars=yes,resizable=yes,width=350,height=270");
}

function isValidDate(date) {
    return /^(\d{4}\-\d{2}-\d{2})$/.test(date);
}
